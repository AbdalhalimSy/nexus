<?php

namespace Tests\Feature;

use App\Models\AgentToken;
use App\Models\EmailAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_requires_authentication(): void
    {
        foreach (['/api/overview', '/api/accounts', '/api/agents', '/api/approvals', '/api/audit-logs', '/api/settings'] as $path) {
            $this->getJson($path)->assertUnauthorized();
        }
    }

    public function test_owner_can_log_in_and_wrong_password_is_rejected(): void
    {
        $this->owner();

        $this->postJson('/api/auth/login', ['email' => 'owner@test.local', 'password' => 'wrong-password'])->assertStatus(422);
        $this->assertGuest();

        $this->postJson('/api/auth/login', ['email' => 'owner@test.local', 'password' => 'Correct-horse-42-battery'])
            ->assertOk()
            ->assertJsonPath('authenticated', true);
        $this->assertAuthenticated();
    }

    public function test_login_is_rate_limited(): void
    {
        $this->owner();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['email' => 'owner@test.local', 'password' => 'nope-'.$i]);
        }

        $this->postJson('/api/auth/login', ['email' => 'owner@test.local', 'password' => 'Correct-horse-42-battery'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', fn ($m) => str_contains($m, 'Too many attempts'));
    }

    public function test_login_is_rate_limited_per_ip_across_emails(): void
    {
        $this->owner();
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/auth/login', ['email' => "guess{$i}@test.local", 'password' => 'nope']);
        }

        $this->postJson('/api/auth/login', ['email' => 'owner@test.local', 'password' => 'Correct-horse-42-battery'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', fn ($m) => str_contains($m, 'Too many attempts'));
        $this->assertGuest();
    }

    public function test_mail_credentials_are_encrypted_at_rest_and_never_returned(): void
    {
        $this->actingAs($this->owner());

        $response = $this->postJson('/api/accounts', [
            'name' => 'Work',
            'email_address' => 'work@example.com',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'password' => 'super-secret-mailbox-pw',
        ])->assertCreated();

        $this->assertStringNotContainsString('super-secret-mailbox-pw', $response->getContent());
        $response->assertJsonPath('data.has_password', true);

        $raw = DB::table('email_accounts')->where('email_address', 'work@example.com')->value('credentials');
        $this->assertStringNotContainsString('super-secret-mailbox-pw', $raw);
        $this->assertSame('super-secret-mailbox-pw', EmailAccount::where('email_address', 'work@example.com')->first()->credentials['password']);

        $id = $response->json('data.id');
        foreach (["/api/accounts/{$id}", '/api/accounts', '/api/overview', '/api/permissions'] as $path) {
            $this->assertStringNotContainsString('super-secret-mailbox-pw', $this->getJson($path)->assertOk()->getContent(), $path);
        }
    }

    public function test_private_or_ip_mail_hosts_are_rejected(): void
    {
        config(['nexus.mail.allow_private_hosts' => false]);
        $this->actingAs($this->owner());
        $base = [
            'name' => 'Bad', 'email_address' => 'bad@example.com',
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'password' => 'x',
        ];

        $this->postJson('/api/accounts', ['imap_host' => '169.254.169.254'] + $base)->assertStatus(422)->assertJsonValidationErrors('imap_host');
        $this->postJson('/api/accounts', ['smtp_host' => 'smtp.internal'] + $base)->assertStatus(422)->assertJsonValidationErrors('smtp_host');
        $this->assertDatabaseCount('email_accounts', 0);
    }

    public function test_plaintext_mail_connections_are_rejected_without_dev_override(): void
    {
        config(['nexus.mail.allow_private_hosts' => false]);
        $this->actingAs($this->owner());

        $this->postJson('/api/accounts', [
            'name' => 'Plain',
            'email_address' => 'plain@example.com',
            'imap_host' => 'imap.example.com',
            'imap_port' => 143,
            'imap_encryption' => 'none',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 25,
            'smtp_encryption' => 'none',
            'password' => 'x',
        ])->assertStatus(422)->assertJsonValidationErrors(['imap_encryption', 'smtp_encryption']);
    }

    public function test_a_token_can_be_created_with_no_expiry(): void
    {
        $this->actingAs($this->owner());

        $created = $this->postJson('/api/agents', [
            'name' => 'Expiry agent',
            'client_type' => 'other',
            'expires_in_days' => 0,
        ])->assertCreated();

        $initial = AgentToken::query()->where('token_prefix', substr($created->json('token'), 0, 12))->first();
        $this->assertNotNull($initial);
        $this->assertNull($initial->expires_at);

        $issued = $this->postJson('/api/agents/'.$created->json('data.id').'/tokens', [
            'name' => 'manual',
            'expires_in_days' => 0,
        ])->assertOk();

        $manual = AgentToken::query()->where('token_prefix', substr($issued->json('token'), 0, 12))->first();
        $this->assertNotNull($manual);
        $this->assertNull($manual->expires_at);
    }

    public function test_only_a_revoked_token_can_be_deleted(): void
    {
        $this->actingAs($this->owner());
        $created = $this->postJson('/api/agents', [
            'name' => 'Delete token agent',
            'client_type' => 'other',
            'expires_in_days' => 0,
        ])->assertCreated();

        $agentId = $created->json('data.id');
        $token = AgentToken::query()->where('token_prefix', substr($created->json('token'), 0, 12))->firstOrFail();

        $this->deleteJson("/api/agents/{$agentId}/tokens/{$token->id}/record")
            ->assertStatus(422);

        $this->assertModelExists($token);

        $this->deleteJson("/api/agents/{$agentId}/tokens/{$token->id}")->assertOk();
        $this->deleteJson("/api/agents/{$agentId}/tokens/{$token->id}/record")->assertOk();

        $this->assertModelMissing($token);
    }

    public function test_security_headers_are_present_on_the_dashboard(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy');
    }
}
