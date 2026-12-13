<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AgentToken;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class McpOAuthTest extends TestCase
{
    use RefreshDatabase;

    private const REDIRECT = 'https://client.example/oauth/callback';

    protected function setUp(): void
    {
        parent::setUp();
        app(SettingsService::class)->update(['mcp_oauth_enabled' => true]);
    }

    private function registerClient(array $overrides = []): string
    {
        return $this->postJson('/oauth/register', array_merge([
            'client_name' => 'Claude',
            'redirect_uris' => [self::REDIRECT],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
        ], $overrides))->assertCreated()->json('client_id');
    }

    private function pkce(): array
    {
        $verifier = Str::random(64);

        return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
    }

    /** Runs authorize + owner consent and returns [code, verifier, clientId]. */
    private function authorizeCode(?string $clientId = null, array $consent = ['new_agent_name' => 'Claude']): array
    {
        $clientId ??= $this->registerClient();
        [$verifier, $challenge] = $this->pkce();

        $location = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT,
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => 'xyz', 'scope' => 'mcp',
            'resource' => config('app.url').'/mcp',
        ]))->assertRedirect()->headers->get('Location');
        $this->assertMatchesRegularExpression('#/connect/[A-Za-z0-9]{40}$#', $location);
        $id = basename($location);

        $this->actingAs($this->owner())->getJson("/api/oauth-requests/{$id}")
            ->assertOk()->assertJsonPath('data.client.name', 'Claude')->assertJsonPath('data.redirect.host', 'client.example');

        $redirect = $this->postJson("/api/oauth-requests/{$id}/approve", $consent)->assertOk()->json('redirect');
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $params);
        $this->assertStringStartsWith(self::REDIRECT.'?', $redirect);
        $this->assertSame('xyz', $params['state']);
        $this->assertSame(rtrim(config('app.url'), '/'), $params['iss']);

        return [$params['code'], $verifier, $clientId];
    }

    private function exchange(string $code, string $verifier, string $clientId)
    {
        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier,
            'client_id' => $clientId, 'redirect_uri' => self::REDIRECT,
        ]);
    }

    public function test_metadata_and_challenge_are_published_when_enabled(): void
    {
        $base = rtrim(config('app.url'), '/');
        $this->getJson('/.well-known/oauth-protected-resource')->assertOk()
            ->assertJsonPath('resource', $base.'/mcp')
            ->assertJsonPath('authorization_servers.0', $base);
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonPath('token_endpoint_auth_methods_supported', ['none'])
            ->assertJsonPath('registration_endpoint', $base.'/oauth/register');

        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="'.$base.'/.well-known/oauth-protected-resource"');
    }

    public function test_everything_is_hidden_when_disabled(): void
    {
        app(SettingsService::class)->update(['mcp_oauth_enabled' => false]);

        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound()->assertJsonPath('error', 'not_supported');
        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT]])->assertNotFound();
        $this->post('/oauth/token', ['grant_type' => 'authorization_code'])->assertNotFound();
        $this->get('/oauth/authorize?client_id=x')->assertNotFound();
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized()->assertHeaderMissing('WWW-Authenticate');
    }

    public function test_registration_only_accepts_safe_redirect_uris(): void
    {
        foreach (['http://evil.example/cb', 'javascript:alert(1)', 'https://ok.example/cb#frag', 'data:text/html,x'] as $bad) {
            $this->postJson('/oauth/register', ['redirect_uris' => [$bad]])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
        }
        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT], 'token_endpoint_auth_method' => 'client_secret_basic'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');

        $this->postJson('/oauth/register', ['client_name' => 'Cursor', 'redirect_uris' => ['cursor://anysphere.cursor-retrieval/oauth/callback', 'http://127.0.0.1:33418/callback']])
            ->assertCreated()->assertJsonPath('token_endpoint_auth_method', 'none');
    }

    public function test_full_flow_issues_a_working_token_bound_to_the_chosen_agent(): void
    {
        [$code, $verifier, $clientId] = $this->authorizeCode();

        $tokens = $this->exchange($code, $verifier, $clientId)->assertOk()
            ->assertJsonPath('token_type', 'Bearer')->assertHeader('Cache-Control', 'no-store, private')->json();
        $this->assertSame(3600, $tokens['expires_in']);
        $this->assertStringStartsWith('nxr_', $tokens['refresh_token']);

        $agent = Agent::where('name', 'Claude')->firstOrFail();
        $this->assertSame('claude', $agent->client_type ?? 'claude');
        $this->assertSame(1, $agent->tokens()->count());

        // New agents can see nothing until the owner grants a mailbox.
        $this->mcpCall($tokens['access_token'], 'list_email_accounts')->assertOk()
            ->assertJsonPath('result.structuredContent.accounts', []);
    }

    public function test_pkce_and_code_reuse_are_enforced(): void
    {
        [$code, $verifier, $clientId] = $this->authorizeCode();

        $this->exchange($code, Str::random(64), $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $access = $this->exchange($code, $verifier, $clientId)->assertOk()->json('access_token');

        // Replaying the code revokes what it issued.
        $this->exchange($code, $verifier, $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->mcpCall($access, 'list_email_accounts')->assertUnauthorized();
    }

    public function test_refresh_rotates_and_reuse_ends_the_session(): void
    {
        [$code, $verifier, $clientId] = $this->authorizeCode();
        $first = $this->exchange($code, $verifier, $clientId)->json();

        $second = $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $clientId])->assertOk()->json();
        $this->assertNotSame($first['access_token'], $second['access_token']);
        $this->mcpCall($first['access_token'], 'list_email_accounts')->assertUnauthorized();
        $this->mcpCall($second['access_token'], 'list_email_accounts')->assertOk();
        $this->assertSame(1, AgentToken::count(), 'A connection shows as a single credential.');

        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $clientId])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->mcpCall($second['access_token'], 'list_email_accounts')->assertUnauthorized();
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $second['refresh_token'], 'client_id' => $clientId])->assertStatus(400);
    }

    public function test_revoking_the_credential_in_the_dashboard_ends_the_connection(): void
    {
        [$code, $verifier, $clientId] = $this->authorizeCode();
        $tokens = $this->exchange($code, $verifier, $clientId)->json();
        $agent = Agent::where('name', 'Claude')->firstOrFail();
        $token = $agent->tokens()->firstOrFail();

        $this->actingAs($this->owner())->deleteJson("/api/agents/{$agent->uuid}/tokens/{$token->id}")->assertSuccessful();

        $this->mcpCall($tokens['access_token'], 'list_email_accounts')->assertUnauthorized();
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_connection_can_be_bound_to_an_existing_agent_and_suspension_applies(): void
    {
        [$agent] = $this->agentWithToken('Existing assistant');
        [$code, $verifier, $clientId] = $this->authorizeCode(consent: ['agent_id' => $agent->uuid]);
        $tokens = $this->exchange($code, $verifier, $clientId)->json();
        $this->assertSame(2, $agent->tokens()->count());

        $this->actingAs($this->owner())->postJson("/api/agents/{$agent->uuid}/status", ['status' => 'suspended'])->assertSuccessful();
        $this->mcpCall($tokens['access_token'], 'list_email_accounts')->assertUnauthorized();
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId])->assertStatus(400);
    }

    public function test_bad_redirect_is_never_followed_and_deny_returns_access_denied(): void
    {
        $clientId = $this->registerClient();
        [, $challenge] = $this->pkce();

        $this->get('/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => 'https://attacker.example/cb', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256']))
            ->assertStatus(400)->assertHeaderMissing('Location');

        // Missing PKCE is reported back to the verified redirect URI.
        $this->get('/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'state' => 's1']))
            ->assertRedirectContains(self::REDIRECT.'?error=invalid_request');

        $location = $this->get('/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => 's2']))
            ->headers->get('Location');
        $redirect = $this->actingAs($this->owner())->postJson('/api/oauth-requests/'.basename($location).'/deny')->assertOk()->json('redirect');
        $this->assertStringContainsString('error=access_denied', $redirect);
        $this->assertStringContainsString('state=s2', $redirect);
    }

    public function test_consent_api_requires_the_owner(): void
    {
        $this->getJson('/api/oauth-requests/'.Str::random(40))->assertUnauthorized();
        $this->postJson('/api/oauth-requests/'.Str::random(40).'/approve', ['new_agent_name' => 'x'])->assertUnauthorized();
    }
}
