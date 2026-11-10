<?php

namespace App\Services\Email\Imap;

use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\Streams\StreamInterface;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionFailedException;

/**
 * IMAP connection that dials a pre-validated IP address while verifying the
 * TLS certificate against the original hostname. Certificate verification is
 * always on, and a failed STARTTLS upgrade aborts instead of continuing in plaintext.
 */
class PinnedImapConnection extends ImapConnection
{
    public function __construct(StreamInterface $stream, private readonly string $peerName)
    {
        parent::__construct($stream);
    }

    protected function getDefaultSocketOptions(string $transport, array $proxy = [], bool $validateCert = true): array
    {
        return [
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'peer_name' => $this->peerName,
                'SNI_enabled' => true,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ],
        ];
    }

    public function startTls(): void
    {
        $this->send('STARTTLS', tag: $tag);
        $this->assertTaggedResponse($tag);

        $result = $this->stream->setSocketSetCrypto(true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);

        if ($result !== true) {
            $this->stream->close();
            throw new ImapConnectionFailedException('STARTTLS negotiation failed; refusing to continue without TLS.');
        }
    }
}
