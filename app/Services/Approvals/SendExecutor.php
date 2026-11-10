<?php

namespace App\Services\Approvals;

use App\Models\SendAttempt;
use App\Models\SendRequest;
use App\Security\AuditLogger;
use App\Services\Email\MailReader;
use App\Services\Email\MessageComposer;
use App\Services\Email\SmtpSender;
use DirectoryTree\ImapEngine\Mailbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Executes an approved send request at most once per approval.
 */
class SendExecutor
{
    public function __construct(
        private readonly PayloadCanonicalizer $canonicalizer,
        private readonly MessageComposer $composer,
        private readonly SmtpSender $smtp,
        private readonly MailReader $reader,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  'owner'|'agent'  $triggeredBy
     */
    public function execute(SendRequest $request, string $triggeredBy): SendRequest
    {
        // Atomic claim: exactly one caller can move approved → sending.
        $claimed = SendRequest::whereKey($request->id)
            ->where('status', 'approved')
            ->whereColumn('approved_payload_hash', 'payload_hash')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->update([
                'status' => 'sending',
                'sending_started_at' => now(),
                'attempt_count' => DB::raw('attempt_count + 1'),
                'updated_at' => now(),
            ]);

        $request->refresh();

        if ($claimed !== 1) {
            if (in_array($request->status, ['sending', 'sent', 'uncertain'], true)) {
                return $request; // Already handled by another call: never send twice.
            }
            throw new SendWorkflowException("Request is not ready to send (status '{$request->status}'".($request->isExpired() ? ', expired' : '').').');
        }

        $attempt = SendAttempt::create([
            'send_request_id' => $request->id,
            'attempt_number' => $request->attempt_count,
            'triggered_by' => $triggeredBy,
            'started_at' => now(),
        ]);

        if (! hash_equals($request->payload_hash, $this->canonicalizer->hash($request->payload))) {
            return $this->finish($request, $attempt, ['outcome' => 'failed', 'smtp_response' => null, 'error' => 'Payload integrity check failed; nothing was sent.'], 'critical');
        }

        $account = $request->emailAccount;
        if (! $account || ! $account->isUsable() || $account->sendingDisabled()) {
            return $this->finish($request, $attempt, ['outcome' => 'failed', 'smtp_response' => null, 'error' => 'Source account is not available for sending.']);
        }

        @set_time_limit(120);

        try {
            $email = $this->composer->compose($request->payload);
        } catch (Throwable $e) {
            return $this->finish($request, $attempt, ['outcome' => 'failed', 'smtp_response' => null, 'error' => 'Could not build the message: '.Str::limit($e->getMessage(), 200)]);
        }

        $result = $this->smtp->send($account, $email);
        $request = $this->finish($request, $attempt, $result);

        if ($result['outcome'] === 'sent' && ($account->restrictions['save_to_sent'] ?? $account->provider === 'imap')) {
            $this->appendToSent($request, $email->toString());
        }

        return $request;
    }

    private function finish(SendRequest $request, SendAttempt $attempt, array $result, string $severity = 'info'): SendRequest
    {
        $attempt->update([
            'outcome' => $result['outcome'],
            'smtp_response' => $result['smtp_response'],
            'error' => $result['error'],
            'finished_at' => now(),
        ]);

        SendRequest::whereKey($request->id)->where('status', 'sending')->update([
            'status' => $result['outcome'],
            'sent_at' => $result['outcome'] === 'sent' ? now() : null,
            'last_error' => $result['error'],
            'updated_at' => now(),
        ]);
        $request->refresh();

        $context = ['request' => $request->uuid, 'attempt' => $attempt->attempt_number, 'triggered_by' => $attempt->triggered_by];
        $outcome = $result['outcome'] === 'sent' ? 'success' : 'failed';
        $severity = $result['outcome'] === 'uncertain' ? 'warning' : $severity;

        if ($request->agent && $attempt->triggered_by === 'agent') {
            $this->audit->agent($request->agent, 'send', 'send_'.$result['outcome'], $outcome, $context + ['error' => $result['error']], $request->emailAccount, $severity);
        } else {
            $this->audit->owner('send', 'send_'.$result['outcome'], $outcome, $context + ['error' => $result['error']], $request->emailAccount, $severity);
        }

        return $request;
    }

    private function appendToSent(SendRequest $request, string $raw): void
    {
        try {
            $account = $request->emailAccount;
            $this->reader->withMailbox($account, function (Mailbox $mailbox) use ($account, $raw) {
                $folder = $account->sent_folder;
                if (! $folder) {
                    foreach ($mailbox->folders()->get() as $candidate) {
                        if (in_array('\\sent', array_map('strtolower', $candidate->flags()), true)) {
                            $folder = $candidate->path();
                            break;
                        }
                    }
                }
                if ($folder) {
                    $mailbox->folders()->findOrFail($folder)->messages()->append($raw, ['\\Seen']);
                }
            });
        } catch (Throwable) {
            // Best effort only: delivery already succeeded.
        }
    }
}
