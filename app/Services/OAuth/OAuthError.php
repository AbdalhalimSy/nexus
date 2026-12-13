<?php

namespace App\Services\OAuth;

use RuntimeException;

/** An OAuth error response (RFC 6749 section 5.2 / 4.1.2.1). */
class OAuthError extends RuntimeException
{
    public function __construct(
        public readonly string $error,
        string $description,
        public readonly int $status = 400,
    ) {
        parent::__construct($description);
    }

    public function toArray(): array
    {
        return ['error' => $this->error, 'error_description' => $this->getMessage()];
    }
}
