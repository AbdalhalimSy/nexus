<?php

namespace App\Services\Email\Providers;

class GmailProvider extends OAuthMailProvider
{
    protected function configKey(): string
    {
        return 'google';
    }

    public function key(): string
    {
        return 'gmail';
    }

    public function label(): string
    {
        return 'Gmail (Google OAuth)';
    }

    protected function extraAuthorizationParams(): array
    {
        return ['access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'true'];
    }
}
