<?php

namespace App\Services\Email\Providers;

class MicrosoftProvider extends OAuthMailProvider
{
    protected function configKey(): string
    {
        return 'microsoft';
    }

    public function label(): string
    {
        return 'Microsoft 365 / Outlook (OAuth)';
    }

    protected function extraAuthorizationParams(): array
    {
        return ['response_mode' => 'query', 'prompt' => 'select_account'];
    }
}
