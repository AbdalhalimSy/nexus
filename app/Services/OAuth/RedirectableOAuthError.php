<?php

namespace App\Services\OAuth;

/** An authorization error that may be sent back to the client's verified redirect URI. */
class RedirectableOAuthError extends OAuthError
{
    public function __construct(string $error, string $description, public readonly string $redirectUri, public readonly ?string $state)
    {
        parent::__construct($error, $description);
    }
}
