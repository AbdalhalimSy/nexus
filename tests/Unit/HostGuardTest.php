<?php

namespace Tests\Unit;

use App\Security\HostGuard;
use App\Security\UnsafeHostException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HostGuardTest extends TestCase
{
    private function guard(): HostGuard
    {
        config(['nexus.mail.allow_private_hosts' => false]);

        return new HostGuard;
    }

    public static function blockedIps(): array
    {
        return [
            ['127.0.0.1'], ['10.1.2.3'], ['172.16.0.1'], ['192.168.1.1'], ['169.254.169.254'],
            ['100.64.0.1'], ['0.0.0.0'], ['::1'], ['fe80::1'], ['fc00::1'], ['::ffff:127.0.0.1'],
            ['2002:7f00:1::1'], ['2001::1'], ['fec0::1'], ['::a9fe:a9fe'],
        ];
    }

    #[DataProvider('blockedIps')]
    public function test_private_and_reserved_addresses_are_not_public(string $ip): void
    {
        $this->assertFalse($this->guard()->isPublicIp($ip));
    }

    public function test_public_addresses_are_allowed(): void
    {
        $this->assertTrue($this->guard()->isPublicIp('8.8.8.8'));
        $this->assertTrue($this->guard()->isPublicIp('2606:4700:4700::1111'));
    }

    public function test_ip_literals_and_internal_names_are_rejected(): void
    {
        foreach (['127.0.0.1', 'localhost', 'mail.corp', 'imap.internal', 'nodot'] as $host) {
            try {
                $this->guard()->validateHostname($host);
                $this->fail("Host {$host} should be rejected");
            } catch (UnsafeHostException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_public_hostname_resolving_to_private_address_is_blocked(): void
    {
        config(['nexus.mail.allow_private_hosts' => false]);
        $guard = new HostGuard(fn () => ['93.184.216.34', '10.0.0.5']);

        $this->expectException(UnsafeHostException::class);
        $this->expectExceptionMessage('private or reserved');
        $guard->resolve('imap.attacker.example', 993, [993]);
    }

    public function test_resolution_pins_the_vetted_ip(): void
    {
        config(['nexus.mail.allow_private_hosts' => false]);
        $endpoint = (new HostGuard(fn () => ['93.184.216.34']))->resolve('imap.example.com', 993, [993]);

        $this->assertSame('93.184.216.34', $endpoint->ip);
        $this->assertSame('imap.example.com', $endpoint->host);
    }

    public function test_disallowed_port_is_rejected(): void
    {
        $this->expectException(UnsafeHostException::class);
        $this->guard()->resolve('imap.example.com', 22, [993, 143]);
    }

    public function test_dev_ports_are_only_added_when_private_hosts_are_allowed(): void
    {
        config(['nexus.mail.dev_ports' => [3143, 3025]]);

        $this->assertNotContains(3143, $this->guard()->imapPorts());

        config(['nexus.mail.allow_private_hosts' => true]);
        $this->assertContains(3143, (new HostGuard)->imapPorts());
        $this->assertContains(3025, (new HostGuard)->smtpPorts());
    }
}
