<?php

namespace Tests;

use App\Models\Agent;
use App\Models\AgentAccountPermission;
use App\Models\EmailAccount;
use App\Models\User;
use App\Services\Agents\AgentService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase must never touch a real database.
        if (config('database.connections.mysql.database') !== 'saya_nexus_testing' || config('database.default') !== 'mysql') {
            throw new RuntimeException('Tests must run against the saya_nexus_testing database.');
        }
    }

    protected function owner(): User
    {
        return User::query()->first() ?? User::create(['name' => 'Owner', 'email' => 'owner@test.local', 'password' => 'Correct-horse-42-battery']);
    }

    protected function account(array $overrides = []): EmailAccount
    {
        $account = new EmailAccount;
        $account->forceFill(array_merge([
            'name' => 'Test mailbox',
            'email_address' => 'mailbox'.random_int(1000, 999999).'@example.com',
            'provider' => 'imap',
            'auth_type' => 'password',
            'imap_host' => 'imap.example.invalid',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'smtp_host' => 'smtp.example.invalid',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'status' => 'active',
            'restrictions' => ['read_only' => false, 'disable_sending' => false, 'save_to_sent' => false],
        ], $overrides));
        $account->credentials = $overrides['credentials'] ?? ['password' => 'mailbox-secret-123'];
        $account->save();

        return $account;
    }

    /** @return array{0: Agent, 1: string} */
    protected function agentWithToken(string $name = 'Agent'): array
    {
        $service = app(AgentService::class);
        $agent = $service->create(['name' => $name, 'client_type' => 'other']);

        return [$agent, $service->issueToken($agent, 'test')['token']];
    }

    protected function grant(Agent $agent, EmailAccount $account, array $abilities): AgentAccountPermission
    {
        return AgentAccountPermission::create(array_merge(
            ['agent_id' => $agent->id, 'email_account_id' => $account->id],
            array_fill_keys($abilities, true),
        ));
    }

    /** Stateless (2026-07-28) MCP tools/call. */
    protected function mcpCall(string $token, string $tool, array $arguments = [])
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/call',
            'Mcp-Name' => $tool,
        ])->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => $tool,
                'arguments' => (object) $arguments,
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientInfo' => ['name' => 'phpunit', 'version' => '1'],
                    'io.modelcontextprotocol/clientCapabilities' => (object) [],
                ],
            ],
        ]);
    }
}
