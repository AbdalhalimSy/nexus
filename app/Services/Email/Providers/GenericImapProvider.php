<?php

namespace App\Services\Email\Providers;

use App\Models\EmailAccount;
use App\Services\Email\ConnectionSettings;
use App\Services\Email\MailOperationException;

class GenericImapProvider implements MailProvider
{
    public function key(): string
    {
        return 'imap';
    }

    public function label(): string
    {
        return 'IMAP / SMTP';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function imapSettings(EmailAccount $account): ConnectionSettings
    {
        return new ConnectionSettings(
            host: (string) $account->imap_host,
            port: (int) $account->imap_port,
            encryption: (string) $account->imap_encryption,
            username: (string) ($account->username ?: $account->email_address),
            secret: $this->password($account),
            authMode: 'password',
        );
    }

    public function smtpSettings(EmailAccount $account): ConnectionSettings
    {
        $creds = $account->credentials ?? [];
        $username = ($creds['smtp_username'] ?? '') ?: ($account->username ?: $account->email_address);
        $secret = ($creds['smtp_password'] ?? '') ?: $this->password($account);

        return new ConnectionSettings(
            host: (string) $account->smtp_host,
            port: (int) $account->smtp_port,
            encryption: (string) $account->smtp_encryption,
            username: (string) $username,
            secret: (string) $secret,
            authMode: 'password',
        );
    }

    public function capabilities(): array
    {
        return [
            'read' => true,
            'search' => true,
            'folders' => true,
            'attachments' => true,
            'threads' => true,
            'send' => true,
            'server_drafts' => false,
            'oauth' => false,
        ];
    }

    private function password(EmailAccount $account): string
    {
        $password = $account->credentials['password'] ?? null;
        if (! is_string($password) || $password === '') {
            throw new MailOperationException('This account has no stored password. Edit the account to reconnect it.');
        }

        return $password;
    }
}
