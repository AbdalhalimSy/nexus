<?php

namespace App\Services\Email;

use App\Models\EmailAccount;
use App\Security\HostGuard;
use App\Security\UnsafeHostException;
use Illuminate\Support\Str;

/**
 * Creates or updates IMAP mailboxes from owner-supplied rows.
 * Callers must not log the password field.
 */
class MailboxImporter
{
    public function __construct(
        private readonly AccountService $accounts,
        private readonly HostGuard $hosts,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{email: string, result: string, imap: bool, smtp: bool, error: ?string}>
     */
    public function import(array $rows): array
    {
        if (count($rows) > 20) {
            throw new MailOperationException('Refusing to import more than 20 mailboxes at once.');
        }

        $results = [];
        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                throw new MailOperationException('Account row '.($index + 1).' is not an object.');
            }
            $results[] = $this->importOne($row);
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{email: string, result: string, imap: bool, smtp: bool, error: ?string}
     */
    private function importOne(array $row): array
    {
        $email = strtolower(trim((string) ($row['email'] ?? '')));
        $password = (string) ($row['password'] ?? '');
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new MailOperationException('One row has an invalid email address.');
        }
        if ($password === '' || strlen($password) > 1000) {
            throw new MailOperationException("Missing password for {$email}.");
        }

        $data = [
            'name' => Str::limit(trim((string) ($row['name'] ?? $email)), 120, ''),
            'email_address' => $email,
            'from_name' => ($row['from_name'] ?? '') !== '' ? Str::limit(trim((string) $row['from_name']), 120, '') : null,
            'username' => strtolower(trim((string) ($row['username'] ?? $email))),
            'imap_host' => strtolower(trim((string) ($row['imap_host'] ?? ''))),
            'imap_port' => (int) ($row['imap_port'] ?? 0),
            'imap_encryption' => (string) ($row['imap_encryption'] ?? ''),
            'smtp_host' => strtolower(trim((string) ($row['smtp_host'] ?? ''))),
            'smtp_port' => (int) ($row['smtp_port'] ?? 0),
            'smtp_encryption' => (string) ($row['smtp_encryption'] ?? ''),
            'password' => $password,
            'restrictions' => [
                'read_only' => false,
                'disable_sending' => false,
                'save_to_sent' => true,
            ],
        ];

        if ($data['name'] === '') {
            throw new MailOperationException("Missing name for {$email}.");
        }
        foreach (['imap_encryption', 'smtp_encryption'] as $field) {
            if (! in_array($data[$field], ['ssl', 'starttls'], true)) {
                throw new MailOperationException("Encryption for {$email} must be ssl or starttls.");
            }
        }
        if (! in_array($data['imap_port'], config('nexus.mail.imap_ports'), true) || ! in_array($data['smtp_port'], config('nexus.mail.smtp_ports'), true)) {
            throw new MailOperationException("Port for {$email} is not allowed.");
        }
        try {
            $this->hosts->validateHostname($data['imap_host']);
            $this->hosts->validateHostname($data['smtp_host']);
        } catch (UnsafeHostException $e) {
            throw new MailOperationException($e->getMessage());
        }

        $existing = EmailAccount::query()->where('email_address', $email)->where('provider', 'imap')->first();
        $account = $existing
            ? $this->accounts->update($existing, $data)
            : $this->accounts->create($data);

        $imap = $this->accounts->testImap($account);
        $smtp = $this->accounts->testSmtp($account->refresh());
        $error = $imap['error'] ?? $smtp['error'] ?? null;
        if (is_string($error)) {
            $error = str_replace($password, '[redacted]', $error);
        }

        return [
            'email' => $email,
            'result' => $existing ? 'updated' : 'created',
            'imap' => (bool) ($imap['ok'] ?? false),
            'smtp' => (bool) ($smtp['ok'] ?? false),
            'error' => $error,
        ];
    }
}
