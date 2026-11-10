<?php

namespace App\Services\Email;

use App\Models\EmailAccount;
use App\Security\AuditLogger;
use App\Services\Email\Providers\ProviderRegistry;
use Illuminate\Support\Str;

class AccountService
{
    public function __construct(
        private readonly MailReader $reader,
        private readonly SmtpSender $smtp,
        private readonly ProviderRegistry $providers,
        private readonly AuditLogger $audit,
    ) {}

    public function create(array $data): EmailAccount
    {
        $account = new EmailAccount;
        $this->fill($account, $data);
        $account->provider = 'imap';
        $account->auth_type = 'password';
        $account->status = 'active';
        $account->credentials = $this->credentialsFrom($data, []);
        $account->capabilities = $this->providers->get('imap')->capabilities();
        $account->save();

        // New accounts are denied to every agent by default: no permission rows are created.
        $this->audit->owner('account', 'account_created', 'success', ['account' => $account->uuid, 'email' => $account->email_address], $account);

        return $account;
    }

    public function update(EmailAccount $account, array $data): EmailAccount
    {
        $this->fill($account, $data);

        if ($account->provider === 'imap') {
            $creds = $this->credentialsFrom($data, $account->credentials ?? []);
            if ($creds !== ($account->credentials ?? [])) {
                $account->credentials = $creds;
                $account->status = $account->status === 'disconnected' ? 'active' : $account->status;
                $account->imap_health = 'unknown';
                $account->smtp_health = 'unknown';
            }
        }

        $account->save();
        $this->audit->owner('account', 'account_updated', 'success', ['account' => $account->uuid, 'fields' => array_keys(array_diff_key($data, array_flip(['password', 'smtp_password'])))], $account);

        return $account;
    }

    private function fill(EmailAccount $account, array $data): void
    {
        $fields = ['name', 'email_address', 'from_name', 'sent_folder', 'drafts_folder'];
        if (($account->provider ?? 'imap') === 'imap') {
            array_push($fields, 'imap_host', 'imap_port', 'imap_encryption', 'smtp_host', 'smtp_port', 'smtp_encryption', 'username');
        }

        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                if (in_array($field, ['imap_host', 'smtp_host', 'email_address'], true) && is_string($value)) {
                    $value = strtolower(trim($value));
                }
                $account->{$field} = $value === '' ? null : $value;
            }
        }

        if (array_key_exists('restrictions', $data) && is_array($data['restrictions'])) {
            $account->restrictions = [
                'read_only' => (bool) ($data['restrictions']['read_only'] ?? false),
                'disable_sending' => (bool) ($data['restrictions']['disable_sending'] ?? false),
                'save_to_sent' => (bool) ($data['restrictions']['save_to_sent'] ?? true),
            ];
        }
    }

    private function credentialsFrom(array $data, array $existing): array
    {
        $creds = $existing;
        foreach (['password', 'smtp_username', 'smtp_password'] as $key) {
            if (isset($data[$key]) && $data[$key] !== '') {
                $creds[$key] = (string) $data[$key];
            }
        }
        if (array_key_exists('smtp_username', $data) && ($data['smtp_username'] === '' || $data['smtp_username'] === null)) {
            unset($creds['smtp_username']);
        }

        return $creds;
    }

    public function testImap(EmailAccount $account): array
    {
        try {
            $result = $this->reader->testConnection($account);
            $caps = array_map('strtoupper', $result['capabilities']);
            $sent = collect($result['folders'])->firstWhere('special_use', 'sent');
            $drafts = collect($result['folders'])->firstWhere('special_use', 'drafts');

            $account->forceFill([
                'imap_health' => 'ok',
                'imap_checked_at' => now(),
                'last_error' => null,
                'sent_folder' => $account->sent_folder ?: ($sent['path'] ?? null),
                'drafts_folder' => $account->drafts_folder ?: ($drafts['path'] ?? null),
                'capabilities' => array_merge($account->capabilities ?? [], [
                    'imap_move' => in_array('MOVE', $caps, true),
                    'imap_uidplus' => in_array('UIDPLUS', $caps, true),
                    'imap_sort' => in_array('SORT', $caps, true),
                    'imap_idle' => in_array('IDLE', $caps, true),
                ]),
            ])->save();

            $this->audit->owner('account', 'imap_test', 'success', ['account' => $account->uuid], $account);

            return ['ok' => true, 'inbox_messages' => $result['inbox_messages'], 'inbox_unseen' => $result['inbox_unseen'], 'folders' => count($result['folders'])];
        } catch (MailOperationException $e) {
            $account->forceFill(['imap_health' => 'error', 'imap_checked_at' => now(), 'last_error' => Str::limit($e->getMessage(), 490)])->save();
            $this->audit->owner('account', 'imap_test', 'failed', ['account' => $account->uuid, 'error' => $e->getMessage()], $account, 'warning');

            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public function testSmtp(EmailAccount $account): array
    {
        try {
            $this->smtp->test($account);
            $account->forceFill(['smtp_health' => 'ok', 'smtp_checked_at' => now()])->save();
            $this->audit->owner('account', 'smtp_test', 'success', ['account' => $account->uuid], $account);

            return ['ok' => true];
        } catch (MailOperationException $e) {
            $account->forceFill(['smtp_health' => 'error', 'smtp_checked_at' => now(), 'last_error' => Str::limit($e->getMessage(), 490)])->save();
            $this->audit->owner('account', 'smtp_test', 'failed', ['account' => $account->uuid, 'error' => $e->getMessage()], $account, 'warning');

            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** Wipe stored credentials and stop all access, keeping the record and its history. */
    public function disconnect(EmailAccount $account): void
    {
        $account->credentials = null;
        $account->status = 'disconnected';
        $account->imap_health = 'unknown';
        $account->smtp_health = 'unknown';
        $account->save();
        $account->sendRequests()->whereIn('status', ['pending', 'approved'])->update(['status' => 'cancelled', 'decision_note' => 'Account disconnected']);

        $this->audit->owner('account', 'account_disconnected', 'success', ['account' => $account->uuid], $account, 'warning');
    }

    public function present(EmailAccount $account, bool $detailed = false): array
    {
        $data = [
            'id' => $account->uuid,
            'name' => $account->name,
            'email_address' => $account->email_address,
            'from_name' => $account->from_name,
            'provider' => $account->provider,
            'auth_type' => $account->auth_type,
            'status' => $account->status,
            'has_credentials' => $account->hasCredentials(),
            'imap_health' => $account->imap_health,
            'smtp_health' => $account->smtp_health,
            'imap_checked_at' => $account->imap_checked_at?->toIso8601String(),
            'smtp_checked_at' => $account->smtp_checked_at?->toIso8601String(),
            'last_error' => $account->last_error,
            'capabilities' => $account->capabilities ?? [],
            'restrictions' => array_merge(['read_only' => false, 'disable_sending' => false, 'save_to_sent' => $account->provider === 'imap'], $account->restrictions ?? []),
        ];

        if ($detailed) {
            $creds = $account->credentials ?? [];
            $data += [
                'imap_host' => $account->imap_host,
                'imap_port' => $account->imap_port,
                'imap_encryption' => $account->imap_encryption,
                'smtp_host' => $account->smtp_host,
                'smtp_port' => $account->smtp_port,
                'smtp_encryption' => $account->smtp_encryption,
                'username' => $account->username,
                'smtp_username' => $creds['smtp_username'] ?? null,
                'has_password' => ! empty($creds['password']),
                'has_smtp_password' => ! empty($creds['smtp_password']),
                'sent_folder' => $account->sent_folder,
                'drafts_folder' => $account->drafts_folder,
                'created_at' => $account->created_at?->toIso8601String(),
            ];
        }

        return $data;
    }
}
