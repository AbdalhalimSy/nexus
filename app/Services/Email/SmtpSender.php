<?php

namespace App\Services\Email;

use App\Models\EmailAccount;
use App\Security\HostGuard;
use App\Security\UnsafeHostException;
use App\Services\Email\Providers\ProviderRegistry;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\PlainAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;
use Throwable;

class SmtpSender
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly HostGuard $hostGuard,
    ) {}

    private function transport(EmailAccount $account): EsmtpTransport
    {
        $settings = $this->providers->for($account)->smtpSettings($account);
        $plaintextAllowed = $this->hostGuard->allowPrivateHosts();

        if (! in_array($settings->encryption, ['ssl', 'starttls'], true) && ! $plaintextAllowed) {
            throw new MailOperationException('SMTP connections must use SSL/TLS or STARTTLS.');
        }

        try {
            $endpoint = $this->hostGuard->resolve($settings->host, $settings->port, $this->hostGuard->smtpPorts());
        } catch (UnsafeHostException $e) {
            throw new MailOperationException($e->getMessage());
        }

        $authenticators = $settings->authMode === 'oauth'
            ? [new XOAuth2Authenticator]
            : [new PlainAuthenticator, new LoginAuthenticator];

        $transport = new EsmtpTransport($endpoint->connectAddress(), $endpoint->port, $settings->encryption === 'ssl', null, null, null, $authenticators);
        $transport->setUsername($settings->username);
        $transport->setPassword($settings->secret);
        $transport->setLocalDomain(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');

        if ($settings->encryption === 'none') {
            // Dev-only plaintext: do not upgrade opportunistically to a certificate we would then reject.
            $transport->setAutoTls(false);
        }
        if ($settings->encryption === 'starttls') {
            $transport->setRequireTls(true);
        }

        /** @var SocketStream $stream */
        $stream = $transport->getStream();
        $stream->setTimeout((float) config('nexus.mail.timeout'));
        $stream->setStreamOptions([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'peer_name' => $endpoint->host,
                'SNI_enabled' => true,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ],
        ]);

        return $transport;
    }

    public function test(EmailAccount $account): array
    {
        $transport = $this->transport($account);

        try {
            $transport->start();
            $transport->stop();

            return ['ok' => true];
        } catch (Throwable $e) {
            throw new MailOperationException($this->describe($e));
        }
    }

    /**
     * @return array{outcome: 'sent'|'failed'|'uncertain', smtp_response: ?string, error: ?string}
     */
    public function send(EmailAccount $account, Email $email): array
    {
        try {
            $transport = $this->transport($account);
        } catch (MailOperationException $e) {
            return ['outcome' => 'failed', 'smtp_response' => null, 'error' => $e->getMessage()];
        }

        try {
            $sent = $transport->send($email, Envelope::create($email));
            $transport->stop();

            return ['outcome' => 'sent', 'smtp_response' => Str::limit((string) ($sent?->getMessageId() ?? ''), 250), 'error' => null];
        } catch (TransportExceptionInterface $e) {
            // Once DATA has been issued the server may have accepted the message even though
            // we saw an error (e.g. connection dropped before the final 250). Never auto-retry those.
            $debug = method_exists($e, 'getDebug') ? $e->getDebug() : '';
            $afterData = str_contains($debug, "> DATA\r\n") || str_contains($debug, "> DATA\n") || str_contains($debug, '> BDAT');

            return [
                'outcome' => $afterData ? 'uncertain' : 'failed',
                'smtp_response' => null,
                'error' => $this->describe($e),
            ];
        } catch (Throwable $e) {
            report($e);

            return ['outcome' => 'uncertain', 'smtp_response' => null, 'error' => 'Unexpected error during SMTP delivery.'];
        }
    }

    private function describe(Throwable $e): string
    {
        $message = $e->getMessage();
        $lower = strtolower($message);

        return match (true) {
            str_contains($lower, 'certificate') || str_contains($lower, 'ssl') || str_contains($lower, 'tls') => 'SMTP TLS negotiation failed (certificate not verified or TLS unsupported).',
            str_contains($lower, 'authenticat') || str_contains($message, '535') => 'SMTP authentication failed.',
            str_contains($lower, 'timed out') || str_contains($lower, 'timeout') => 'SMTP connection timed out.',
            str_contains($lower, 'could not be established') => 'Could not connect to the SMTP server.',
            preg_match('/\b(5\d\d|4\d\d)\b[^\r\n]{0,160}/', $message, $m) === 1 => 'SMTP server responded: '.Str::limit($m[0], 160),
            default => 'SMTP delivery failed.',
        };
    }
}
