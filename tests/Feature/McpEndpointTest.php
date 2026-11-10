<?php

namespace Tests\Feature;

use App\Services\Agents\AgentService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpEndpointTest extends TestCase
{
    use RefreshDatabase;

    private function initialize(string $token)
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json, text/event-stream'])
            ->postJson('/mcp', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'phpunit', 'version' => '1']],
            ]);
    }

    public function test_requests_without_a_valid_token_are_rejected(): void
    {
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertUnauthorized()
            ->assertHeaderMissing('WWW-Authenticate')
            ->assertJsonPath('error.message', 'Missing or invalid agent credential.');

        $this->withHeaders(['Authorization' => 'Bearer nxa_'.str_repeat('x', 48)])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertUnauthorized()
            ->assertHeaderMissing('WWW-Authenticate');
    }

    public function test_get_and_head_return_json_method_not_allowed(): void
    {
        [, $token] = $this->agentWithToken();
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'text/html'];

        $get = $this->withHeaders($headers)->get('/mcp');
        $get->assertStatus(405)
            ->assertHeader('Allow', 'POST, DELETE, OPTIONS')
            ->assertJsonPath('error.message', 'Method Not Allowed');
        $this->assertStringContainsString('application/json', (string) $get->headers->get('Content-Type'));
        $this->assertStringNotContainsString('<html', strtolower($get->getContent()));

        $head = $this->call('HEAD', '/mcp', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_ACCEPT' => 'text/html',
        ]);
        $head->assertStatus(405);
        $this->assertStringContainsString('application/json', (string) $head->headers->get('Content-Type'));
    }

    public function test_options_does_not_require_an_agent(): void
    {
        $this->call('OPTIONS', '/mcp', server: [
            'HTTP_ORIGIN' => 'https://example.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertNoContent()
            ->assertHeader('Allow', 'POST, DELETE, OPTIONS');
    }

    public function test_oauth_discovery_is_json_and_has_no_metadata(): void
    {
        $paths = [
            '/.well-known/oauth-protected-resource',
            '/.well-known/oauth-protected-resource/mcp',
            '/.well-known/oauth-authorization-server',
            '/.well-known/oauth-authorization-server/mcp',
            '/.well-known/openid-configuration',
            '/register',
            '/mcp/register',
        ];

        foreach ($paths as $path) {
            foreach (['GET', 'POST'] as $method) {
                $response = $this->call($method, $path, server: ['HTTP_ACCEPT' => 'text/html', 'CONTENT_TYPE' => 'application/json']);
                $response->assertNotFound();
                $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'), $method.' '.$path);
                $this->assertStringNotContainsString('<html', strtolower($response->getContent()), $method.' '.$path);
                $response->assertJsonPath('error', 'not_supported');
                $this->assertArrayNotHasKey('authorization_servers', $response->json());
                $this->assertArrayNotHasKey('registration_endpoint', $response->json());
                $response->assertHeaderMissing('WWW-Authenticate');
            }
        }
    }

    public function test_unsupported_mcp_method_is_json_without_an_accept_header(): void
    {
        $response = $this->call('PUT', '/mcp', server: ['HTTP_ACCEPT' => 'text/html']);
        $response->assertStatus(405);
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('<html', strtolower($response->getContent()));
    }

    public function test_handshake_session_and_tool_listing(): void
    {
        [, $token] = $this->agentWithToken();

        $init = $this->initialize($token)->assertOk()->assertJsonPath('result.serverInfo.name', 'saya-nexus');
        $session = $init->headers->get('Mcp-Session-Id');
        $this->assertNotEmpty($session);

        $list = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json, text/event-stream',
            'Mcp-Session-Id' => $session,
            'MCP-Protocol-Version' => '2025-06-18',
        ])->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])->assertOk();

        $names = collect($list->json('result.tools'))->pluck('name')->sort()->values()->all();
        $this->assertCount(20, $names);
        foreach (['list_email_accounts', 'read_email', 'request_email_send', 'send_approved_email', 'move_email'] as $expected) {
            $this->assertContains($expected, $names);
        }
        foreach ($names as $name) {
            $this->assertStringNotContainsString('delete_email', $name === 'delete_email_draft' ? '' : $name, 'No permanent-deletion tool may exist.');
        }
    }

    public function test_sessions_are_bound_to_the_agent_that_created_them(): void
    {
        [, $tokenA] = $this->agentWithToken('A');
        [, $tokenB] = $this->agentWithToken('B');
        $session = $this->initialize($tokenA)->headers->get('Mcp-Session-Id');

        $this->withHeaders([
            'Authorization' => 'Bearer '.$tokenB,
            'Accept' => 'application/json, text/event-stream',
            'Mcp-Session-Id' => $session,
            'MCP-Protocol-Version' => '2025-06-18',
        ])->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])->assertNotFound();
    }

    public function test_new_accounts_are_denied_by_default(): void
    {
        [, $token] = $this->agentWithToken();
        $account = $this->account();

        $this->mcpCall($token, 'list_email_accounts')->assertOk()->assertJsonPath('result.structuredContent.accounts', []);
        $this->mcpCall($token, 'get_email_account', ['account_id' => $account->uuid])
            ->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', 'Email account not found or not permitted for this agent.');
    }

    public function test_unknown_and_unpermitted_accounts_are_indistinguishable(): void
    {
        [$agent, $token] = $this->agentWithToken();
        $mine = $this->account();
        $other = $this->account();
        $this->grant($agent, $mine, ['can_read']);

        $unknown = $this->mcpCall($token, 'get_email_account', ['account_id' => '00000000-0000-4000-8000-000000000000'])->json('result.content.0.text');
        $forbidden = $this->mcpCall($token, 'get_email_account', ['account_id' => $other->uuid])->json('result.content.0.text');
        $this->assertSame($unknown, $forbidden);

        $this->mcpCall($token, 'list_email_accounts')->assertJsonCount(1, 'result.structuredContent.accounts')
            ->assertJsonPath('result.structuredContent.accounts.0.account_id', $mine->uuid);
    }

    public function test_abilities_are_enforced_per_account(): void
    {
        [$agent, $token] = $this->agentWithToken();
        $account = $this->account();
        $this->grant($agent, $account, ['can_read']);

        $this->mcpCall($token, 'search_emails', ['account_id' => $account->uuid, 'query' => 'invoice'])
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', fn ($t) => str_contains($t, 'can_search'));

        $this->mcpCall($token, 'create_email_draft', ['account_id' => $account->uuid, 'to' => ['a@example.com'], 'body_text' => 'x'])
            ->assertJsonPath('result.isError', true);
    }

    public function test_read_only_account_restriction_overrides_grants(): void
    {
        [$agent, $token] = $this->agentWithToken();
        $account = $this->account(['restrictions' => ['read_only' => true, 'disable_sending' => false, 'save_to_sent' => false]]);
        $this->grant($agent, $account, ['can_read', 'can_draft', 'can_request_send']);

        $this->mcpCall($token, 'request_email_send', ['account_id' => $account->uuid, 'to' => ['a@example.com'], 'subject' => 's', 'body_text' => 'b'])
            ->assertJsonPath('result.isError', true);
        $this->assertDatabaseCount('send_requests', 0);
    }

    public function test_credential_lifecycle_revocation_rotation_and_suspension(): void
    {
        $service = app(AgentService::class);
        [$agent, $token] = $this->agentWithToken();
        $this->mcpCall($token, 'list_email_accounts')->assertOk();

        $rotated = $service->rotate($agent)['token'];
        $this->mcpCall($token, 'list_email_accounts')->assertUnauthorized();
        $this->mcpCall($rotated, 'list_email_accounts')->assertOk();

        $service->setStatus($agent->refresh(), 'suspended');
        $this->mcpCall($rotated, 'list_email_accounts')->assertUnauthorized();

        $service->setStatus($agent->refresh(), 'active');
        $this->mcpCall($rotated, 'list_email_accounts')->assertOk();

        $service->revokeToken($agent->tokens()->whereNull('revoked_at')->firstOrFail());
        $this->mcpCall($rotated, 'list_email_accounts')->assertUnauthorized();
    }

    public function test_tokens_are_stored_hashed(): void
    {
        [$agent, $token] = $this->agentWithToken();
        $stored = $agent->tokens()->first();

        $this->assertNotSame($token, $stored->token_hash);
        $this->assertSame(hash('sha256', $token), $stored->token_hash);
    }

    public function test_mcp_kill_switch(): void
    {
        [, $token] = $this->agentWithToken();
        app(SettingsService::class)->update(['mcp_enabled' => false]);

        $this->mcpCall($token, 'list_email_accounts')->assertStatus(503);
    }

    public function test_untrusted_host_header_is_rejected(): void
    {
        [, $token] = $this->agentWithToken();

        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json, text/event-stream', 'Host' => 'evil.example'])
            ->postJson('http://evil.example/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'x', 'version' => '1']]])
            ->assertStatus(403);
    }
}
