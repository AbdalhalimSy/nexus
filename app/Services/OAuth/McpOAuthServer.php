<?php

namespace App\Services\OAuth;

use App\Models\Agent;
use App\Models\AgentToken;
use App\Models\OAuthAuthCode;
use App\Models\OAuthClient;
use App\Models\OAuthRefreshToken;
use App\Security\AuditLogger;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * OAuth 2.1 authorization server for MCP clients (MCP authorization spec 2025-06-18):
 * protected resource metadata (RFC 9728), authorization server metadata (RFC 8414),
 * dynamic client registration (RFC 7591), authorization code + PKCE S256, rotating
 * refresh tokens, and resource indicators (RFC 8707).
 *
 * The owner approves every connection on a consent screen and binds it to an agent.
 * The access token is an ordinary short-lived agent credential, so the agent's
 * per-mailbox permissions, suspension and revocation apply unchanged.
 */
class McpOAuthServer
{
    private const BLOCKED_SCHEMES = ['http', 'https', 'javascript', 'data', 'file', 'vbscript', 'about', 'blob', 'ftp', 'ws', 'wss'];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get('mcp_oauth_enabled');
    }

    public function issuer(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public function resource(): string
    {
        return $this->issuer().'/'.trim((string) config('nexus.mcp.path', 'mcp'), '/');
    }

    public function protectedResourceMetadataUrl(): string
    {
        return $this->issuer().'/.well-known/oauth-protected-resource';
    }

    public function protectedResourceMetadata(): array
    {
        return [
            'resource' => $this->resource(),
            'authorization_servers' => [$this->issuer()],
            'scopes_supported' => [config('nexus.mcp_oauth.scope')],
            'bearer_methods_supported' => ['header'],
            'resource_name' => config('nexus.name'),
        ];
    }

    public function authorizationServerMetadata(): array
    {
        return [
            'issuer' => $this->issuer(),
            'authorization_endpoint' => $this->issuer().'/oauth/authorize',
            'token_endpoint' => $this->issuer().'/oauth/token',
            'registration_endpoint' => $this->issuer().'/oauth/register',
            'scopes_supported' => [config('nexus.mcp_oauth.scope')],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
        ];
    }

    // ------------------------------------------------------------------ registration

    public function register(array $input, ?string $ip): OAuthClient
    {
        $uris = $input['redirect_uris'] ?? null;
        if (! is_array($uris) || $uris === [] || count($uris) > 10) {
            throw new OAuthError('invalid_redirect_uri', 'Provide between 1 and 10 redirect_uris.');
        }
        foreach ($uris as $uri) {
            if (! is_string($uri) || ! $this->acceptableRedirectUri($uri)) {
                throw new OAuthError('invalid_redirect_uri', 'Redirect URIs must use https, a loopback http address, or a private-use scheme, and must not contain a fragment.');
            }
        }

        $method = $input['token_endpoint_auth_method'] ?? 'none';
        if ($method !== 'none') {
            throw new OAuthError('invalid_client_metadata', 'Only public clients (token_endpoint_auth_method "none") with PKCE are supported.');
        }
        foreach ((array) ($input['grant_types'] ?? ['authorization_code']) as $grant) {
            if (! in_array($grant, ['authorization_code', 'refresh_token'], true)) {
                throw new OAuthError('invalid_client_metadata', 'Unsupported grant type: '.Str::limit((string) $grant, 40));
            }
        }
        foreach ((array) ($input['response_types'] ?? ['code']) as $type) {
            if ($type !== 'code') {
                throw new OAuthError('invalid_client_metadata', 'Only the "code" response type is supported.');
            }
        }

        if (OAuthClient::count() >= (int) config('nexus.mcp_oauth.max_clients')) {
            throw new OAuthError('temporarily_unavailable', 'Client registration limit reached. Ask the owner to remove unused clients.', 503);
        }

        $name = $this->clean((string) ($input['client_name'] ?? ''), 120) ?: 'MCP client';
        $clientUri = isset($input['client_uri']) && is_string($input['client_uri']) && str_starts_with($input['client_uri'], 'https://')
            ? Str::limit($input['client_uri'], 490, '') : null;

        $client = OAuthClient::create([
            'client_id' => 'nxc_'.Str::random(32),
            'name' => $name,
            'redirect_uris' => array_values($uris),
            'client_uri' => $clientUri,
            'registration_ip' => $ip,
        ]);

        $this->audit->system('security', 'oauth_client_registered', 'success', ['client' => $client->client_id, 'name' => $name, 'redirect_hosts' => $this->redirectHosts($uris)], 'warning');

        return $client;
    }

    public function registrationResponse(OAuthClient $client): array
    {
        return [
            'client_id' => $client->client_id,
            'client_id_issued_at' => $client->created_at?->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => config('nexus.mcp_oauth.scope'),
        ];
    }

    // ------------------------------------------------------------------ authorization

    /**
     * Validates an authorization request. Errors about the client or redirect URI are
     * thrown with redirect=false (never redirect to an unverified URI); the rest carry
     * the validated redirect target.
     *
     * @return array{client: OAuthClient, redirect_uri: string, state: ?string, code_challenge: string, resource: ?string}
     */
    public function validateAuthorizationRequest(array $q): array
    {
        $client = is_string($q['client_id'] ?? null) ? OAuthClient::where('client_id', $q['client_id'])->first() : null;
        if (! $client) {
            throw new OAuthError('invalid_client', 'Unknown client_id. Register the client first.');
        }

        $redirect = $q['redirect_uri'] ?? null;
        if ($redirect === null && count($client->redirect_uris) === 1) {
            $redirect = $client->redirect_uris[0];
        }
        if (! is_string($redirect) || ! $this->redirectRegistered($client, $redirect)) {
            throw new OAuthError('invalid_request', 'redirect_uri does not match a URI registered for this client.');
        }

        $state = isset($q['state']) && is_string($q['state']) ? Str::limit($q['state'], 1000, '') : null;
        $fail = fn (string $error, string $message) => new RedirectableOAuthError($error, $message, $redirect, $state);

        if (($q['response_type'] ?? null) !== 'code') {
            throw $fail('unsupported_response_type', 'Only response_type=code is supported.');
        }
        $challenge = $q['code_challenge'] ?? null;
        if (! is_string($challenge) || ! preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge)) {
            throw $fail('invalid_request', 'A PKCE code_challenge (S256) is required.');
        }
        if (($q['code_challenge_method'] ?? null) !== 'S256') {
            throw $fail('invalid_request', 'code_challenge_method must be S256.');
        }
        $resource = $q['resource'] ?? null;
        if ($resource !== null && (! is_string($resource) || ! $this->isOurResource($resource))) {
            throw $fail('invalid_target', 'The requested resource is not this MCP server.');
        }

        return ['client' => $client, 'redirect_uri' => $redirect, 'state' => $state, 'code_challenge' => $challenge, 'resource' => $resource];
    }

    /** Parks a validated request for the consent screen. Returns its opaque id. */
    public function park(array $validated): string
    {
        $id = Str::random(40);
        Cache::put($this->requestKey($id), [
            'client_id' => $validated['client']->id,
            'redirect_uri' => $validated['redirect_uri'],
            'state' => $validated['state'],
            'code_challenge' => $validated['code_challenge'],
            'resource' => $validated['resource'],
        ], now()->addMinutes((int) config('nexus.mcp_oauth.request_minutes')));

        return $id;
    }

    /** @return array{client: OAuthClient, redirect_uri: string, state: ?string, code_challenge: string, resource: ?string}|null */
    public function parked(string $id): ?array
    {
        if (! preg_match('/^[A-Za-z0-9]{40}$/', $id)) {
            return null;
        }
        $data = Cache::get($this->requestKey($id));
        $client = $data ? OAuthClient::find($data['client_id']) : null;

        return $client ? ['client' => $client] + $data : null;
    }

    /** Owner approved: issues a one-time code bound to the agent and returns the redirect URL. */
    public function approve(string $id, Agent $agent): string
    {
        $request = $this->parked($id) ?? throw new OAuthError('invalid_request', 'This sign-in request has expired. Start again from the client.', 404);
        Cache::forget($this->requestKey($id));

        if (! $agent->isActive()) {
            throw new OAuthError('invalid_request', 'The selected agent is not active.', 422);
        }

        $code = Str::random(64);
        OAuthAuthCode::create([
            'code_hash' => hash('sha256', $code),
            'oauth_client_id' => $request['client']->id,
            'agent_id' => $agent->id,
            'redirect_uri' => $request['redirect_uri'],
            'code_challenge' => $request['code_challenge'],
            'resource' => $request['resource'],
            'expires_at' => now()->addSeconds((int) config('nexus.mcp_oauth.code_seconds')),
        ]);

        $this->audit->owner('agent', 'oauth_authorized', 'success', ['agent' => $agent->uuid, 'client' => $request['client']->client_id, 'client_name' => $request['client']->name, 'redirect_host' => parse_url($request['redirect_uri'], PHP_URL_HOST)], severity: 'warning');

        return $this->redirectWith($request['redirect_uri'], ['code' => $code, 'state' => $request['state'], 'iss' => $this->issuer()]);
    }

    public function deny(string $id): string
    {
        $request = $this->parked($id) ?? throw new OAuthError('invalid_request', 'This sign-in request has expired.', 404);
        Cache::forget($this->requestKey($id));
        $this->audit->owner('agent', 'oauth_denied', 'success', ['client' => $request['client']->client_id, 'client_name' => $request['client']->name]);

        return $this->redirectWith($request['redirect_uri'], ['error' => 'access_denied', 'error_description' => 'The owner declined the request.', 'state' => $request['state'], 'iss' => $this->issuer()]);
    }

    public function errorRedirect(RedirectableOAuthError $e): string
    {
        return $this->redirectWith($e->redirectUri, ['error' => $e->error, 'error_description' => $e->getMessage(), 'state' => $e->state, 'iss' => $this->issuer()]);
    }

    // ------------------------------------------------------------------ token endpoint

    public function token(array $input): array
    {
        return match ($input['grant_type'] ?? null) {
            'authorization_code' => $this->exchangeCode($input),
            'refresh_token' => $this->refresh($input),
            default => throw new OAuthError('unsupported_grant_type', 'Supported grant types: authorization_code, refresh_token.'),
        };
    }

    private function exchangeCode(array $input): array
    {
        $client = $this->client($input);
        $code = is_string($input['code'] ?? null) ? $input['code'] : '';
        $verifier = is_string($input['code_verifier'] ?? null) ? $input['code_verifier'] : '';

        return $this->throwIfError(DB::transaction(function () use ($client, $code, $verifier, $input) {
            $row = OAuthAuthCode::where('code_hash', hash('sha256', $code))->lockForUpdate()->first();

            if (! $row || $row->oauth_client_id !== $client->id) {
                throw new OAuthError('invalid_grant', 'Invalid authorization code.');
            }
            if ($row->used_at !== null) {
                // Replay: revoke whatever the first exchange issued (RFC 6749 section 4.1.2).
                // Returned, not thrown, so the revocation commits with this transaction.
                $this->revokeIssued($row->agent_token_id);
                $this->audit->system('security', 'oauth_code_replayed', 'denied', ['client' => $client->client_id], 'critical');

                return new OAuthError('invalid_grant', 'Authorization code already used.');
            }
            if ($row->expires_at->isPast()) {
                throw new OAuthError('invalid_grant', 'Authorization code expired.');
            }
            if (($input['redirect_uri'] ?? $row->redirect_uri) !== $row->redirect_uri) {
                throw new OAuthError('invalid_grant', 'redirect_uri does not match the authorization request.');
            }
            if (! preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) || ! hash_equals($row->code_challenge, $this->s256($verifier))) {
                throw new OAuthError('invalid_grant', 'PKCE verification failed.');
            }
            if (isset($input['resource']) && (! is_string($input['resource']) || ! $this->isOurResource($input['resource']))) {
                throw new OAuthError('invalid_target', 'The requested resource is not this MCP server.');
            }
            $agent = $row->agent;
            if (! $agent || ! $agent->isActive()) {
                throw new OAuthError('invalid_grant', 'The agent behind this authorization is no longer active.');
            }

            $row->used_at = now();
            [$response, $token] = $this->issuePair($client, $agent);
            $row->agent_token_id = $token->id;
            $row->save();

            $this->audit->agent($agent, 'auth', 'oauth_token_issued', 'success', ['client' => $client->client_id, 'token_prefix' => $token->token_prefix]);

            return $response;
        }));
    }

    private function refresh(array $input): array
    {
        $client = $this->client($input);
        $plain = is_string($input['refresh_token'] ?? null) ? $input['refresh_token'] : '';

        return $this->throwIfError(DB::transaction(function () use ($client, $plain) {
            $row = OAuthRefreshToken::where('token_hash', hash('sha256', $plain))->lockForUpdate()->first();

            if (! $row || $row->oauth_client_id !== $client->id) {
                throw new OAuthError('invalid_grant', 'Invalid refresh token.');
            }
            if ($row->revoked_at !== null) {
                // A rotated token came back: assume theft and end every session of this client for this agent.
                $live = OAuthRefreshToken::where('oauth_client_id', $client->id)->where('agent_id', $row->agent_id)->whereNull('revoked_at');
                foreach ($live->pluck('agent_token_id')->filter() as $tokenId) {
                    AgentToken::whereKey($tokenId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                }
                $live->update(['revoked_at' => now()]);
                $this->audit->system('security', 'oauth_refresh_reused', 'denied', ['client' => $client->client_id], 'critical');

                return new OAuthError('invalid_grant', 'Refresh token already used.');
            }
            if ($row->expires_at->isPast()) {
                throw new OAuthError('invalid_grant', 'Refresh token expired. Sign in again.');
            }
            $agent = $row->agent;
            if (! $agent || ! $agent->isActive()) {
                throw new OAuthError('invalid_grant', 'The agent behind this authorization is no longer active.');
            }
            // The owner revoked the paired access token in the dashboard.
            if ($row->agent_token_id === null || AgentToken::whereKey($row->agent_token_id)->whereNotNull('revoked_at')->exists()) {
                $row->forceFill(['revoked_at' => now()])->save();

                return new OAuthError('invalid_grant', 'This connection was revoked by the owner.');
            }

            $row->forceFill(['revoked_at' => now()])->save();
            // The superseded access token is deleted, so each connection shows as one credential.
            AgentToken::whereKey($row->agent_token_id)->delete();

            [$response] = $this->issuePair($client, $agent);

            return $response;
        }));
    }

    /** Errors that must not roll back the revocations made before them are returned from the transaction. */
    private function throwIfError(array|OAuthError $result): array
    {
        if ($result instanceof OAuthError) {
            throw $result;
        }

        return $result;
    }

    /** @return array{0: array, 1: AgentToken} */
    private function issuePair(OAuthClient $client, Agent $agent): array
    {
        $minutes = (int) config('nexus.mcp_oauth.access_token_minutes');
        $plain = config('nexus.tokens.prefix').Str::random(48);
        $token = $agent->tokens()->create([
            'name' => Str::limit('OAuth · '.$client->name, 120, ''),
            'token_prefix' => substr($plain, 0, 12),
            'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->addMinutes($minutes),
        ]);

        $refresh = 'nxr_'.Str::random(64);
        OAuthRefreshToken::create([
            'token_hash' => hash('sha256', $refresh),
            'oauth_client_id' => $client->id,
            'agent_id' => $agent->id,
            'agent_token_id' => $token->id,
            'expires_at' => now()->addDays((int) config('nexus.mcp_oauth.refresh_token_days')),
        ]);

        $client->forceFill(['last_used_at' => now()])->save();

        return [[
            'access_token' => $plain,
            'token_type' => 'Bearer',
            'expires_in' => $minutes * 60,
            'refresh_token' => $refresh,
            'scope' => config('nexus.mcp_oauth.scope'),
        ], $token];
    }

    /** Called when the owner revokes an agent credential: its refresh token dies with it. */
    public function revokeForAccessToken(AgentToken $token): void
    {
        OAuthRefreshToken::where('agent_token_id', $token->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** Removes expired codes and dead refresh tokens. */
    public function prune(): int
    {
        $n = OAuthAuthCode::where('expires_at', '<', now()->subDay())->delete();
        $n += OAuthRefreshToken::where(fn ($q) => $q->where('expires_at', '<', now())->orWhere('revoked_at', '<', now()->subDays(7)))->delete();
        $n += AgentToken::where('name', 'like', 'OAuth · %')->where('expires_at', '<', now()->subDay())
            ->whereNotIn('id', OAuthRefreshToken::whereNull('revoked_at')->whereNotNull('agent_token_id')->select('agent_token_id'))
            ->delete();
        // Clients that registered but never finished a sign-in.
        $n += OAuthClient::whereNull('last_used_at')->where('created_at', '<', now()->subDay())->delete();

        return $n;
    }

    // ------------------------------------------------------------------ helpers

    private function client(array $input): OAuthClient
    {
        $client = is_string($input['client_id'] ?? null) ? OAuthClient::where('client_id', $input['client_id'])->first() : null;

        return $client ?? throw new OAuthError('invalid_client', 'Unknown client_id.', 401);
    }

    private function revokeIssued(?int $agentTokenId): void
    {
        if ($agentTokenId) {
            AgentToken::whereKey($agentTokenId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            OAuthRefreshToken::where('agent_token_id', $agentTokenId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }
    }

    private function s256(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function isOurResource(string $resource): bool
    {
        $norm = fn (string $u) => rtrim(strtolower($u), '/');

        return $norm($resource) === $norm($this->resource()) || $norm($resource) === $norm($this->issuer());
    }

    public function acceptableRedirectUri(string $uri): bool
    {
        if (strlen($uri) > 2000 || str_contains($uri, '#') || preg_match('/\s/', $uri)) {
            return false;
        }
        $parts = parse_url($uri);
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme === 'https') {
            return ! empty($parts['host']);
        }
        if ($scheme === 'http') {
            return $this->isLoopback($parts['host'] ?? '');
        }

        // Private-use URI schemes for native apps (RFC 8252 section 7.1), e.g. cursor://.
        return preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme) === 1 && ! in_array($scheme, self::BLOCKED_SCHEMES, true);
    }

    private function redirectRegistered(OAuthClient $client, string $uri): bool
    {
        foreach ($client->redirect_uris as $registered) {
            if (hash_equals($registered, $uri)) {
                return true;
            }
            // Loopback redirects may use any port (RFC 8252 section 7.3).
            $a = parse_url($registered);
            $b = parse_url($uri);
            if (($a['scheme'] ?? '') === 'http' && ($b['scheme'] ?? '') === 'http'
                && $this->isLoopback($a['host'] ?? '') && ($a['host'] ?? '') === ($b['host'] ?? '')
                && ($a['path'] ?? '') === ($b['path'] ?? '') && ($a['query'] ?? '') === ($b['query'] ?? '')) {
                return true;
            }
        }

        return false;
    }

    private function isLoopback(string $host): bool
    {
        return in_array(strtolower($host), ['localhost', '127.0.0.1', '[::1]'], true);
    }

    private function redirectWith(string $uri, array $params): string
    {
        $query = http_build_query(array_filter($params, fn ($v) => $v !== null && $v !== ''), '', '&', PHP_QUERY_RFC3986);

        return $uri.(str_contains($uri, '?') ? '&' : '?').$query;
    }

    private function requestKey(string $id): string
    {
        return 'mcp-oauth-request:'.$id;
    }

    private function redirectHosts(array $uris): array
    {
        return array_values(array_unique(array_map(fn ($u) => (parse_url((string) $u, PHP_URL_SCHEME) ?? '').'://'.(parse_url((string) $u, PHP_URL_HOST) ?? ''), $uris)));
    }

    private function clean(string $value, int $max): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? ''), 0, $max);
    }
}
