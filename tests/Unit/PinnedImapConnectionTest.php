<?php

namespace Tests\Unit;

use App\Services\Email\Imap\PinnedImapConnection;
use DirectoryTree\ImapEngine\Connection\Streams\FakeStream;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PinnedImapConnectionTest extends TestCase
{
    public static function transports(): array
    {
        return [['ssl', true], ['ssl', false], ['starttls', true]];
    }

    #[DataProvider('transports')]
    public function test_certificate_is_verified_against_the_hostname_while_dialing_the_pinned_ip(string $encryption, bool $validateCert): void
    {
        $stream = new class extends FakeStream
        {
            public array $opened = [];

            public function open(?string $transport = null, ?string $host = null, ?int $port = null, ?int $timeout = null, array $options = []): bool
            {
                $this->opened = compact('host', 'options');

                return parent::open($transport, $host, $port, $timeout, $options);
            }
        };
        $stream->feed(['* OK ready', 'TAG1 OK begin TLS']);

        (new PinnedImapConnection($stream, 'imap.example.com'))->connect('203.0.113.10', 993, ['encryption' => $encryption, 'validate_cert' => $validateCert]);

        $this->assertSame('203.0.113.10', $stream->opened['host']);
        $ssl = $stream->opened['options']['ssl'];
        $this->assertSame('imap.example.com', $ssl['peer_name']);
        $this->assertTrue($ssl['verify_peer']);
        $this->assertTrue($ssl['verify_peer_name']);
        $this->assertFalse($ssl['allow_self_signed']);
    }
}
