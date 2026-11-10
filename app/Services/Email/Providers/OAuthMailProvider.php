<?php

namespace App\Services\Email\Providers;

use App\Models\EmailAccount;
use App\Services\Email\ConnectionSettings;
use App\Services\Email\MailOperationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * OAuth 2.0 authorization-code + PKCE adapter using XOAUTH2 over the provider's
 * official IMAP/SMTP endpoints. Token endpoints are fixed configuration values,
 * never user input.
 */
abstract class OAuthMailProvider implements MailProvider
{
    abstract protected function configKey(): string;

    protected function config(string $key): mixed
    {
        return config('nexus.oauth.'.$this->configKey().'.'.$key);
    }

    public function key(): string
    {
        return $this->configKey();
    }

    public function isConfigured(): bool
    {
        return filled($this->config('client_id')) && filled($this->config('client_secret'));
    }

    protected function endpoint(string $key): string
    {
        return str_replace('{tenant}', rawurlencode((string) ($this->config('tenant') ?? 'common')), (string) $this->config($key));
    }

    public function redirectUri(): string
    {
        return route('oauth.callback', ['provider' => $this->key()]);
    }

    /**
     * @return array{url: string, state: string, verifier: string}
     */
    public function authorizationRequest(): array
    {
        $state = Str::random(48);
        $verifier = Str::random(96);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $query = array_merge([
            'client_id' => $this->config('client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', $this->config('scopes')),
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], $this->extraAuthorizationParams());

        return [
            'url' => $this->endpoint('authorize_url').'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            'state' => $state,
            'verifier' => $verifier,
        ];
    }

    protected function extraAuthorizationParams(): array
    {
        return [];
    }

    /**
     * @return array{access_token: string, refresh_token: ?string, expires_at: int, email: ?string}
     */
    public function exchangeCode(string $code, string $verifier): array
    {
        $tokens = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
            'code_verifier' => $verifier,
        ]);

        return [
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'] ?? null,
            'expires_at' => time() + (int) ($tokens['expires_in'] ?? 3600),
            'email' => $this->emailFromIdToken($tokens['id_token'] ?? null),
        ];
    }

    public function accessToken(EmailAccount $account): string
    {
        $creds = $account->credentials ?? [];

        if (! empty($creds['access_token']) && (int) ($creds['expires_at'] ?? 0) > time() + 90) {
            return $creds['access_token'];
        }

        if (empty($creds['refresh_token'])) {
            throw new MailOperationException('OAuth authorization has expired. Reconnect the account from the dashboard.');
        }

        $tokens = $this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $creds['refresh_token'],
            'scope' => implode(' ', $this->config('scopes')),
        ]);

        $creds['access_token'] = $tokens['access_token'];
        $creds['expires_at'] = time() + (int) ($tokens['expires_in'] ?? 3600);
        if (! empty($tokens['refresh_token'])) {
            $creds['refresh_token'] = $tokens['refresh_token'];
        }
        $account->credentials = $creds;
        $account->save();

        return $creds['access_token'];
    }

    private function tokenRequest(array $params): array
    {
        try {
            $response = Http::asForm()
                ->timeout(15)
                ->acceptJson()
                ->post($this->endpoint('token_url'), $params + [
                    'client_id' => $this->config('client_id'),
                    'client_secret' => $this->config('client_secret'),
                ]);
        } catch (Throwable) {
            throw new MailOperationException('Could not reach the '.$this->label().' authorization server.');
        }

        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            $error = (string) $response->json('error', 'unknown_error');
            throw new MailOperationException($this->label().' authorization failed ('.Str::limit($error, 60).'). Reconnect the account.');
        }

        return $response->json();
    }

    private function emailFromIdToken(?string $idToken): ?string
    {
        if (! $idToken || substr_count($idToken, '.') !== 2) {
            return null;
        }
        // Received directly from the token endpoint over TLS (OIDC Core 3.1.3.7), used only to prefill the address.
        $payload = json_decode(base64_decode(strtr(explode('.', $idToken)[1], '-_', '+/')), true);
        $email = $payload['email'] ?? $payload['preferred_username'] ?? null;

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : null;
    }

    public function imapSettings(EmailAccount $account): ConnectionSettings
    {
        $imap = $this->config('imap');

        return new ConnectionSettings($imap['host'], $imap['port'], $imap['encryption'], $account->email_address, $this->accessToken($account), 'oauth');
    }

    public function smtpSettings(EmailAccount $account): ConnectionSettings
    {
        $smtp = $this->config('smtp');

        return new ConnectionSettings($smtp['host'], $smtp['port'], $smtp['encryption'], $account->email_address, $this->accessToken($account), 'oauth');
    }

    public function capabilities(): array
    {
        return [
            'read' => true,
            'search' => true,
            'folders' => true,
            'attachments' => true,
            'threads' => true,
            'send' => true,
            'server_drafts' => false,
            'oauth' => true,
        ];
    }
}
