<?php

namespace App\Services\Email;

final readonly class ConnectionSettings
{
    /**
     * @param  'password'|'oauth'  $authMode
     */
    public function __construct(
        public string $host,
        public int $port,
        public string $encryption,
        public string $username,
        #[\SensitiveParameter] public string $secret,
        public string $authMode,
    ) {}
}
