<?php

namespace App\Services\Email\Imap;

use App\Models\EmailAccount;
use App\Security\HostGuard;
use App\Security\UnsafeHostException;
use App\Services\Email\MailOperationException;
use App\Services\Email\Providers\ProviderRegistry;
use DirectoryTree\ImapEngine\Mailbox;
use Throwable;

class ImapClientFactory
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly HostGuard $hostGuard,
    ) {}

    public function connect(EmailAccount $account): Mailbox
    {
        if (! $account->isUsable()) {
            throw new MailOperationException('This email account is not active or has no credentials.');
        }

        $settings = $this->providers->for($account)->imapSettings($account);
        $plaintextAllowed = $this->hostGuard->allowPrivateHosts();

        if (! in_array($settings->encryption, ['ssl', 'starttls'], true) && ! $plaintextAllowed) {
            throw new MailOperationException('IMAP connections must use SSL/TLS or STARTTLS.');
        }

        try {
            $endpoint = $this->hostGuard->resolve($settings->host, $settings->port, $this->hostGuard->imapPorts());
        } catch (UnsafeHostException $e) {
            throw new MailOperationException($e->getMessage());
        }

        $mailbox = new PinnedMailbox([
            'host' => $endpoint->connectAddress(),
            'peer_name' => $endpoint->host,
            'port' => $endpoint->port,
            // 'none' is a dev-only plaintext option; ImapEngine expects no encryption value for plain TCP.
            'encryption' => $settings->encryption === 'none' ? null : $settings->encryption,
            'username' => $settings->username,
            'password' => $settings->secret,
            'authentication' => $settings->authMode === 'oauth' ? 'oauth' : 'plain',
            'timeout' => (int) config('nexus.mail.timeout'),
            'validate_cert' => true,
            'debug' => false,
        ]);

        try {
            $mailbox->connect();
        } catch (Throwable $e) {
            throw new MailOperationException($this->describe($e));
        }

        return $mailbox;
    }

    private function describe(Throwable $e): string
    {
        $message = strtolower($e->getMessage());

        return match (true) {
            str_contains($message, 'certificate') || str_contains($message, 'ssl') || str_contains($message, 'tls') => 'IMAP TLS negotiation failed (certificate could not be verified or TLS unsupported).',
            str_contains($message, 'authenticat') || str_contains($message, 'login') || str_contains($message, 'credentials') || str_contains($message, 'no [') => 'IMAP authentication failed. Check the username and password / app password.',
            str_contains($message, 'timed out') || str_contains($message, 'timeout') => 'IMAP connection timed out.',
            str_contains($message, 'unable to connect') || str_contains($message, 'refused') => 'Could not connect to the IMAP server.',
            default => 'IMAP operation failed.',
        };
    }
}
