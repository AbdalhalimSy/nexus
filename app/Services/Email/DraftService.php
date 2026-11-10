<?php

namespace App\Services\Email;

use App\Models\Agent;
use App\Models\EmailAccount;
use App\Models\EmailDraft;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Drafts are stored in MySQL (the source of truth). They are not mirrored to the
 * IMAP Drafts folder: updating a server-side draft requires delete + EXPUNGE,
 * which is a destructive operation this platform deliberately avoids.
 */
class DraftService
{
    public function __construct(private readonly ComposeService $compose) {}

    public function create(EmailAccount $account, array $input, ?Agent $agent = null): EmailDraft
    {
        $draft = new EmailDraft(['email_account_id' => $account->id, 'agent_id' => $agent?->id]);
        $this->fill($draft, $input);
        $draft->save();

        return $draft;
    }

    public function update(EmailDraft $draft, array $input): EmailDraft
    {
        $this->fill($draft, $input, partial: true);
        $draft->save();

        return $draft;
    }

    private function fill(EmailDraft $draft, array $input, bool $partial = false): void
    {
        foreach (['to', 'cc', 'bcc'] as $key) {
            if (! $partial || array_key_exists($key, $input)) {
                $value = $input[$key] ?? [];
                $draft->{$key} = $value === [] || $value === '' || $value === null ? [] : $this->compose->recipients($value);
            }
        }
        if (! $partial || array_key_exists('subject', $input)) {
            $draft->subject = mb_substr(trim(preg_replace('/[\r\n]+/', ' ', (string) ($input['subject'] ?? '')) ?? ''), 0, 900);
        }
        $max = (int) config('nexus.mail.max_body_chars');
        foreach (['body_text', 'body_html'] as $key) {
            if (! $partial || array_key_exists($key, $input)) {
                $value = $input[$key] ?? null;
                if ($value !== null && mb_strlen((string) $value) > $max) {
                    throw new MailOperationException('Draft body exceeds '.number_format($max).' characters.');
                }
                $draft->{$key} = $value;
            }
        }
        if (! $partial || array_key_exists('reference', $input)) {
            $ref = $input['reference'] ?? null;
            if (is_array($ref) && ($ref['mode'] ?? 'new') !== 'new') {
                if (! in_array($ref['mode'], ComposeService::MODES, true)) {
                    throw new MailOperationException('Invalid reference mode.');
                }
                $draft->reference = [
                    'mode' => $ref['mode'],
                    'folder' => MailReader::validateFolder((string) ($ref['folder'] ?? '')),
                    'uid' => max(1, (int) ($ref['uid'] ?? 0)),
                    'include_attachments' => (bool) ($ref['include_attachments'] ?? false),
                ];
            } else {
                $draft->reference = null;
            }
        }
    }

    /**
     * @param  list<int>  $accountIds
     */
    public function list(array $accountIds, ?int $agentId = null, int $page = 1, int $perPage = 25): LengthAwarePaginator
    {
        return EmailDraft::query()
            ->whereIn('email_account_id', $accountIds)
            ->when($agentId !== null, fn ($q) => $q->where('agent_id', $agentId))
            ->with('emailAccount:id,uuid,name,email_address')
            ->latest('updated_at')
            ->paginate(min(max($perPage, 1), 50), ['*'], 'page', max(1, $page));
    }

    public function present(EmailDraft $draft): array
    {
        return [
            'draft_id' => $draft->uuid,
            'account_id' => $draft->emailAccount->uuid,
            'account_email' => $draft->emailAccount->email_address,
            'created_by' => $draft->agent_id ? 'agent' : 'owner',
            'agent_name' => $draft->agent?->name,
            'to' => $draft->to ?? [],
            'cc' => $draft->cc ?? [],
            'bcc' => $draft->bcc ?? [],
            'subject' => $draft->subject,
            'body_text' => $draft->body_text,
            'body_html' => $draft->body_html,
            'reference' => $draft->reference,
            'updated_at' => $draft->updated_at?->toIso8601String(),
            'created_at' => $draft->created_at?->toIso8601String(),
        ];
    }

    /** Converts a draft into compose input for buildPayload(). */
    public function toComposeInput(EmailDraft $draft): array
    {
        return [
            ['to' => $draft->to ?? [], 'cc' => $draft->cc ?? [], 'bcc' => $draft->bcc ?? [], 'subject' => $draft->subject, 'body_text' => $draft->body_text ?? '', 'body_html' => $draft->body_html],
            $draft->reference,
        ];
    }
}
