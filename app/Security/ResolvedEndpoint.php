<?php

namespace App\Security;

/**
 * A mail server endpoint whose hostname has been resolved and vetted.
 * Connections must be made to $ip while TLS is verified against $host,
 * so a DNS change between validation and connection cannot redirect traffic.
 */
final readonly class ResolvedEndpoint
{
    public function __construct(
        public string $host,
        public string $ip,
        public int $port,
    ) {}

    public function connectAddress(): string
    {
        return str_contains($this->ip, ':') ? '['.$this->ip.']' : $this->ip;
    }
}
