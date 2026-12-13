<?php

namespace App\Security;

/**
 * Validates user-supplied mail server destinations against SSRF / internal network abuse.
 */
class HostGuard
{
    /** CIDR ranges that must never be reachable, beyond PHP's built-in private/reserved filters. */
    private const BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '255.255.255.255/32',
    ];

    private const BLOCKED_V6_PREFIXES = ['::', '::1', 'fc', 'fd', 'fe8', 'fe9', 'fea', 'feb', 'ff', '64:ff9b', '2001:db8', '2001:0db8'];

    /** @var callable(string): list<string> */
    private $resolver;

    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver ?? self::defaultResolver(...);
    }

    public function allowPrivateHosts(): bool
    {
        return config('nexus.mail.allow_private_hosts') === true && ! app()->isProduction();
    }

    /**
     * Syntactic validation suitable for form validation (no DNS).
     */
    /** @return list<int> */
    public function imapPorts(): array
    {
        return $this->withDevPorts(config('nexus.mail.imap_ports'));
    }

    /** @return list<int> */
    public function smtpPorts(): array
    {
        return $this->withDevPorts(config('nexus.mail.smtp_ports'));
    }

    /**
     * @param  list<int>  $ports
     * @return list<int>
     */
    private function withDevPorts(array $ports): array
    {
        if (! $this->allowPrivateHosts()) {
            return $ports;
        }

        return array_values(array_unique([...$ports, ...config('nexus.mail.dev_ports', [])]));
    }

    public function validateHostname(string $host): void
    {
        $host = strtolower(trim($host));

        if ($host === '' || strlen($host) > 253) {
            throw new UnsafeHostException('Hostname is required and must be at most 253 characters.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (! $this->allowPrivateHosts()) {
                throw new UnsafeHostException('Use the mail server hostname, not an IP address, so TLS certificates can be verified.');
            }

            return;
        }

        if (! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || ! str_contains($host, '.')) {
            if (! ($this->allowPrivateHosts() && $host === 'localhost')) {
                throw new UnsafeHostException('Enter a fully qualified mail server hostname (e.g. imap.example.com).');
            }
        }

        foreach (['.local', '.localhost', '.internal', '.lan', '.home', '.corp', '.intranet'] as $suffix) {
            if (str_ends_with($host, $suffix) && ! $this->allowPrivateHosts()) {
                throw new UnsafeHostException('Internal hostnames are not allowed.');
            }
        }
    }

    /**
     * @param  list<int>  $allowedPorts
     */
    public function resolve(string $host, int $port, array $allowedPorts): ResolvedEndpoint
    {
        $host = strtolower(trim($host));
        $this->validateHostname($host);

        if (! in_array($port, $allowedPorts, true)) {
            throw new UnsafeHostException('Port '.$port.' is not allowed. Allowed: '.implode(', ', $allowedPorts).'.');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->resolver)($host);

        if ($ips === []) {
            throw new UnsafeHostException('The mail server hostname could not be resolved.');
        }

        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip) && ! $this->allowPrivateHosts()) {
                throw new UnsafeHostException('The mail server resolves to a private or reserved network address.');
            }
        }

        return new ResolvedEndpoint($host, $ips[0], $port);
    }

    public function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
            foreach (self::BLOCKED_V4 as $cidr) {
                if ($this->ipv4InCidr($ip, $cidr)) {
                    return false;
                }
            }

            return true;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
            $normalized = strtolower(inet_ntop(inet_pton($ip)));

            // IPv4-mapped (::ffff:a.b.c.d) must be judged as IPv4.
            if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/', $normalized, $m)) {
                return $this->isPublicIp($m[1]);
            }
            if ($normalized === '::' || $normalized === '::1') {
                return false;
            }
            // 6to4 (2002::/16), Teredo (2001:0::/32), site-local (fec0::/10) and the deprecated
            // IPv4-compatible form (::a.b.c.d / ::xxxx:xxxx) can tunnel to internal IPv4 space.
            $bin = inet_pton($ip);
            if (str_starts_with($normalized, '2002:') || substr($bin, 0, 4) === "\x20\x01\x00\x00"
                || (ord($bin[0]) === 0xFE && (ord($bin[1]) & 0xC0) === 0xC0)
                || substr($bin, 0, 12) === str_repeat("\x00", 12)) {
                return false;
            }
            foreach (self::BLOCKED_V6_PREFIXES as $prefix) {
                if ($prefix !== '::' && $prefix !== '::1' && str_starts_with($normalized, $prefix)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    private function ipv4InCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr);
        $mask = $bits === '0' ? 0 : (~0 << (32 - (int) $bits)) & 0xFFFFFFFF;

        return (ip2long($ip) & $mask) === (ip2long($subnet) & $mask);
    }

    /**
     * @return list<string>
     */
    private static function defaultResolver(string $host): array
    {
        $ips = [];
        $v4 = @gethostbynamel($host) ?: [];
        foreach ($v4 as $ip) {
            $ips[] = $ip;
        }
        $records = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (! empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        // Prefer IPv4 first: shared hosts frequently lack outbound IPv6.
        return array_values(array_unique($ips));
    }
}
