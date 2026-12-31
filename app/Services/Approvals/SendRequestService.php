<?php

namespace App\Services\Approvals;

use App\Models\Agent;
use App\Models\EmailAccount;
use App\Models\EmailDraft;
use App\Models\SendRequest;
use App\Models\User;
use App\Security\AuditLogger;
use App\Services\SettingsService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * State machine for outgoing mail:
 *   pending → approved → sending → sent | failed | uncertain
 *   pending → rejected | cancelled | expired
 *   failed → approved (owner retry)    uncertain → approved (owner confirms not delivered)
 * All transitions are conditional UPDATEs so concurrent requests cannot double-transition.
 */
class SendRequestService
{
    public function __construct(
        private readonly PayloadCanonicalizer $canonicalizer,
        private readonly AuditLogger $audit,
        private readonly SettingsService $settings,
    ) {}

    /**
     * @return array{request: SendRequest, replayed: bool}
     */
    public function requestFromAgent(Agent $agent, EmailAccount $account, array $payload, ?string $idempotencyKey = null, ?EmailDraft $draft = null): array
    {
        $scope = 'agent:'.$agent->id;

        if ($idempotencyKey !== null && ($existing = $this->findIdempotent($scope, $idempotencyKey))) {
            return ['request' => $this->assertSameIntent($existing, $payload), 'replayed' => true];
        }

        try {
            $request = SendRequest::create([
                'email_account_id' => $account->id,
                'agent_id' => $agent->id,
                'draft_id' => $draft?->id,
                'source' => 'agent',
                'status' => 'pending',
                'payload' => $payload,
                'payload_hash' => $this->canonicalizer->hash($payload),
                'message_id' => $payload['message_id'],
                'idempotency_key' => $idempotencyKey,
                'idempotency_scope' => $scope,
                'summary' => $this->summary($payload),
                'expires_at' => now()->addHours($this->expireHours()),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Concurrent duplicate with the same idempotency key won the race.
            $existing = $idempotencyKey !== null ? $this->findIdempotent($scope, $idempotencyKey) : null;
            if (! $existing) {
                throw new SendWorkflowException('Could not create the send request. Retry with a new idempotency key.');
            }

            return ['request' => $this->assertSameIntent($existing, $payload), 'replayed' => true];
        }

        $this->audit->agent($agent, 'send', 'send_requested', 'success', [
            'request' => $request->uuid,
            'recipients' => count($payload['to']) + count($payload['cc']) + count($payload['bcc']),
            'attachments' => count($payload['attachments']),
        ], $account);

        return ['request' => $request, 'replayed' => false];
    }

    public function createFromOwner(User $owner, EmailAccount $account, array $payload, ?string $idempotencyKey = null): SendRequest
    {
        $scope = 'owner';
        if ($idempotencyKey !== null && ($existing = $this->findIdempotent($scope, $idempotencyKey))) {
            return $existing;
        }

        $hash = $this->canonicalizer->hash($payload);

        try {
            $request = SendRequest::create([
                'email_account_id' => $account->id,
                'agent_id' => null,
                'source' => 'owner',
                'status' => 'approved',
                'payload' => $payload,
                'payload_hash' => $hash,
                'approved_payload_hash' => $hash,
                'approved_at' => now(),
                'approved_by' => $owner->id,
                'message_id' => $payload['message_id'],
                'idempotency_key' => $idempotencyKey,
                'idempotency_scope' => $scope,
                'summary' => $this->summary($payload),
                'expires_at' => now()->addHour(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->findIdempotent($scope, (string) $idempotencyKey) ?? throw new SendWorkflowException('Duplicate submission.');
        }

        $this->audit->owner('send', 'owner_compose', 'success', ['request' => $request->uuid], $account);

        return $request;
    }

    /**
     * Approve exactly the payload the owner reviewed, identified by its hash.
     */
    public function approve(SendRequest $request, User $owner, string $reviewedHash, ?string $note = null): SendRequest
    {
        if (! hash_equals($request->payload_hash, $reviewedHash)) {
            throw new SendWorkflowException('The reviewed message does not match the stored request. Reload and review again.');
        }
        if (! hash_equals($request->payload_hash, $this->canonicalizer->hash($request->payload))) {
            $this->audit->owner('security', 'payload_integrity_failure', 'failed', ['request' => $request->uuid], severity: 'critical');
            throw new SendWorkflowException('Payload integrity check failed. This request cannot be approved.');
        }

        $updated = SendRequest::whereKey($request->id)
            ->where('status', 'pending')
            ->where('payload_hash', $reviewedHash)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->update([
                'status' => 'approved',
                'approved_payload_hash' => $reviewedHash,
                'approved_at' => now(),
                'approved_by' => $owner->id,
                // Give the agent a full window to send what was just approved.
                'expires_at' => now()->addHours($this->expireHours()),
                'decision_note' => $note !== null ? Str::limit($note, 490) : null,
                'updated_at' => now(),
            ]);

        $request->refresh();
        if ($updated !== 1) {
            throw new SendWorkflowException("Request cannot be approved from status '{$request->status}'".($request->isExpired() ? ' (expired)' : '').'.');
        }

        $this->audit->owner('send', 'send_approved', 'success', ['request' => $request->uuid, 'payload_hash' => $reviewedHash], $request->emailAccount, 'warning');

        return $request;
    }

    public function reject(SendRequest $request, ?string $note = null): SendRequest
    {
        $updated = SendRequest::whereKey($request->id)
            ->whereIn('status', ['pending', 'approved'])
            ->update(['status' => 'rejected', 'rejected_at' => now(), 'decision_note' => $note !== null ? Str::limit($note, 490) : null, 'updated_at' => now()]);

        $request->refresh();
        if ($updated !== 1) {
            throw new SendWorkflowException("Request cannot be rejected from status '{$request->status}'.");
        }
        $this->audit->owner('send', 'send_rejected', 'success', ['request' => $request->uuid], $request->emailAccount);

        return $request;
    }

    /**
     * Owner re-arms a request after a definite failure, or after confirming an
     * uncertain delivery did not arrive. Never automatic.
     */
    public function rearm(SendRequest $request, User $owner, bool $confirmNotDelivered): SendRequest
    {
        $allowed = $confirmNotDelivered ? ['failed', 'uncertain'] : ['failed'];
        $updated = SendRequest::whereKey($request->id)
            ->whereIn('status', $allowed)
            ->whereColumn('approved_payload_hash', 'payload_hash')
            ->update(['status' => 'approved', 'approved_by' => $owner->id, 'approved_at' => now(), 'expires_at' => now()->addHours(24), 'updated_at' => now()]);

        $request->refresh();
        if ($updated !== 1) {
            throw new SendWorkflowException(
                $request->status === 'uncertain'
                    ? 'Delivery outcome is uncertain. Check the recipient/Sent folder, then confirm it was not delivered before retrying.'
                    : "Request cannot be retried from status '{$request->status}'."
            );
        }
        $this->audit->owner('send', 'send_rearmed', 'success', ['request' => $request->uuid, 'confirmed_not_delivered' => $confirmNotDelivered], $request->emailAccount, 'warning');

        return $request;
    }

    /**
     * Housekeeping, safe to call on any request (no worker required).
     */
    public function sweep(): array
    {
        $expired = SendRequest::whereIn('status', ['pending', 'approved'])
            ->whereNotNull('expires_at')->where('expires_at', '<=', now())
            ->update(['status' => 'expired', 'updated_at' => now()]);

        // A PHP process killed mid-delivery leaves "sending" behind; its outcome is unknown.
        $stuck = SendRequest::where('status', 'sending')
            ->where('sending_started_at', '<=', now()->subMinutes(15))
            ->update(['status' => 'uncertain', 'last_error' => 'Delivery process did not report an outcome.', 'updated_at' => now()]);

        return ['expired' => $expired, 'stuck' => $stuck];
    }

    private function expireHours(): int
    {
        return max(1, (int) $this->settings->get('approval_expire_hours'));
    }

    private function findIdempotent(string $scope, string $key): ?SendRequest
    {
        return SendRequest::where('idempotency_scope', $scope)->where('idempotency_key', $key)->first();
    }

    private function assertSameIntent(SendRequest $existing, array $payload): SendRequest
    {
        if (! hash_equals($this->intentHash($existing->payload), $this->intentHash($payload))) {
            throw new SendWorkflowException('This idempotency key was already used for a different message.');
        }

        return $existing;
    }

    /** Hash of the message intent, excluding per-attempt generated values. */
    private function intentHash(array $payload): string
    {
        unset($payload['message_id']);
        $payload['attachments'] = array_map(fn ($a) => ['filename' => $a['filename'] ?? '', 'sha256' => $a['sha256'] ?? ''], $payload['attachments'] ?? []);

        return $this->canonicalizer->hash($payload);
    }

    private function summary(array $payload): string
    {
        $to = implode(', ', array_map(fn ($a) => $a['email'], array_slice($payload['to'], 0, 3)));

        return Str::limit('To '.$to.' — '.($payload['subject'] ?: '(no subject)'), 290);
    }

    public function present(SendRequest $request, bool $forAgent = false): array
    {
        $data = [
            'request_id' => $request->uuid,
            'status' => $request->status,
            'source' => $request->source,
            'account_id' => $request->emailAccount?->uuid,
            'summary' => $request->summary,
            'created_at' => $request->created_at?->toIso8601String(),
            'expires_at' => $request->expires_at?->toIso8601String(),
            'approved_at' => $request->approved_at?->toIso8601String(),
            'rejected_at' => $request->rejected_at?->toIso8601String(),
            'sent_at' => $request->sent_at?->toIso8601String(),
            'attempt_count' => $request->attempt_count,
            'last_error' => $request->last_error,
            'decision_note' => $request->decision_note,
        ];

        $data['next_step'] = match ($request->status) {
            'pending' => 'Awaiting owner approval in the SAYA Nexus dashboard. Poll get_send_request_status; do not resubmit.',
            'approved' => 'Approved. Call send_approved_email to deliver (if permitted), or the owner will send it from the dashboard.',
            'sending' => 'Delivery in progress. Poll again shortly; do not resubmit.',
            'sent' => 'Delivered to the SMTP server.',
            'uncertain' => 'Delivery outcome unknown. The owner must verify; do not resubmit.',
            'failed' => 'Delivery failed. The owner may retry from the dashboard.',
            default => 'No further action is possible for this request.',
        };

        return $data;
    }
}
