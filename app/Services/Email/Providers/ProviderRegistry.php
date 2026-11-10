<?php

namespace App\Services\Email\Providers;

use App\Models\EmailAccount;
use InvalidArgumentException;

class ProviderRegistry
{
    /** @var array<string, MailProvider> */
    private array $providers;

    public function __construct(GenericImapProvider $imap, GmailProvider $gmail, MicrosoftProvider $microsoft)
    {
        $this->providers = [
            $imap->key() => $imap,
            $gmail->key() => $gmail,
            $microsoft->key() => $microsoft,
        ];
    }

    public function get(string $key): MailProvider
    {
        return $this->providers[$key] ?? throw new InvalidArgumentException("Unknown mail provider [{$key}].");
    }

    public function for(EmailAccount $account): MailProvider
    {
        return $this->get($account->provider);
    }

    public function oauth(string $key): OAuthMailProvider
    {
        $provider = $this->get($key);
        if (! $provider instanceof OAuthMailProvider) {
            throw new InvalidArgumentException("Provider [{$key}] does not use OAuth.");
        }

        return $provider;
    }

    /** @return array<int, array<string, mixed>> */
    public function describe(): array
    {
        return array_values(array_map(fn (MailProvider $p) => [
            'key' => $p->key(),
            'label' => $p->label(),
            'configured' => $p->isConfigured(),
            'oauth' => $p instanceof OAuthMailProvider,
            'capabilities' => $p->capabilities(),
        ], $this->providers));
    }
}
