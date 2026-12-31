<?php

namespace Tests\Feature;

use App\Models\SendRequest;
use App\Services\Approvals\ImmutablePayloadException;
use App\Services\Email\SmtpSender;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The SMTP layer is always mocked: these tests never open a network connection or send mail.
 */
class SendApprovalTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAgentRequest(array $abilities = ['can_read', 'can_request_send']): array
    {
        [$agent, $token] = $this->agentWithToken();
        $account = $this->account();
        $this->grant($agent, $account, $abilities);

        $response = $this->mcpCall($token, 'request_email_send', [
            'account_id' => $account->uuid,
            'to' => ['Recipient <recipient@example.net>'],
            'subject' => 'Quarterly report',
            'body_text' => 'Please find the summary below.',
            'idempotency_key' => 'req-0001-abcdef',
        ])->assertOk()->assertJsonPath('result.isError', false);

        return [$agent, $token, $account, SendRequest::where('uuid', $response->json('result.structuredContent.request_id'))->firstOrFail()];
    }

    private function mockSmtp(array $result, int $times = 1): void
    {
        $this->mock(SmtpSender::class, fn ($m) => $m->shouldReceive('send')->times($times)->andReturn($result));
    }

    public function test_agent_request_is_pending_and_cannot_send_itself(): void
    {
        $this->mockSmtp([], 0);
        [, $token, , $request] = $this->setUpAgentRequest(['can_read', 'can_request_send', 'can_execute_approved_send']);

        $this->assertSame('pending', $request->status);
        $this->mcpCall($token, 'send_approved_email', ['request_id' => $request->uuid])->assertJsonPath('result.isError', true);
        $this->assertSame('pending', $request->refresh()->status);
    }

    public function test_idempotent_replay_and_conflicting_reuse(): void
    {
        [, $token, $account, $request] = $this->setUpAgentRequest();
        $args = ['account_id' => $account->uuid, 'to' => ['Recipient <recipient@example.net>'], 'subject' => 'Quarterly report', 'body_text' => 'Please find the summary below.', 'idempotency_key' => 'req-0001-abcdef'];

        $this->mcpCall($token, 'request_email_send', $args)
            ->assertJsonPath('result.structuredContent.request_id', $request->uuid)
            ->assertJsonPath('result.structuredContent.replayed', true);

        $this->mcpCall($token, 'request_email_send', ['subject' => 'Different'] + $args)->assertJsonPath('result.isError', true);
        $this->assertDatabaseCount('send_requests', 1);
    }

    public function test_owner_must_approve_the_exact_payload_hash(): void
    {
        [, , , $request] = $this->setUpAgentRequest();
        $this->actingAs($this->owner());

        $this->postJson("/api/approvals/{$request->uuid}/approve", ['payload_hash' => str_repeat('0', 64), 'send_now' => false])->assertStatus(422);
        $this->assertSame('pending', $request->refresh()->status);

        $this->postJson("/api/approvals/{$request->uuid}/approve", ['payload_hash' => $request->payload_hash, 'send_now' => false])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame($request->payload_hash, $request->refresh()->approved_payload_hash);

        $this->postJson("/api/approvals/{$request->uuid}/approve", ['payload_hash' => $request->payload_hash])->assertStatus(422);
    }

    public function test_approval_window_follows_the_owner_setting_and_falls_back_to_config(): void
    {
        $this->freezeSecond();
        config(['nexus.approvals.expire_hours' => 10]);
        [, , , $request] = $this->setUpAgentRequest();
        $this->assertEquals(now()->addHours(10), $request->expires_at);

        $this->actingAs($this->owner());
        $this->putJson('/api/settings', ['approval_expire_hours' => 5])->assertOk();
        $this->postJson("/api/approvals/{$request->uuid}/approve", ['payload_hash' => $request->payload_hash, 'send_now' => false])->assertOk();

        $this->assertEquals(now()->addHours(5), $request->refresh()->expires_at);
    }

    public function test_payload_is_immutable_once_requested(): void
    {
        [, , , $request] = $this->setUpAgentRequest();
        $payload = $request->payload;
        $payload['to'] = [['email' => 'attacker@evil.example', 'name' => null]];

        $this->expectException(ImmutablePayloadException::class);
        $request->payload = $payload;
        $request->save();
    }

    public function test_approved_request_is_sent_exactly_once(): void
    {
        $this->mockSmtp(['outcome' => 'sent', 'smtp_response' => '250 OK queued', 'error' => null], 1);
        [, $token, , $request] = $this->setUpAgentRequest(['can_read', 'can_request_send', 'can_execute_approved_send']);
        $this->actingAs($this->owner());
        $this->postJson("/api/approvals/{$request->uuid}/approve", ['payload_hash' => $request->payload_hash, 'send_now' => false])->assertOk();

        $this->mcpCall($token, 'send_approved_email', ['request_id' => $request->uuid])
            ->assertJsonPath('result.structuredContent.status', 'sent');

        // Second agent call and an owner call must not trigger another SMTP send (mock allows exactly one).
        $this->mcpCall($token, 'send_approved_email', ['request_id' => $request->uuid])->assertOk();
        $this->postJson("/api/approvals/{$request->uuid}/send")->assertOk()->assertJsonPath('data.status', 'sent');

        $this->assertSame('sent', $request->refresh()->status);
        $this->assertDatabaseCount('send_attempts', 1);
    }

    public function test_uncertain_outcome_is_never_retried_automatically(): void
    {
        $this->mockSmtp(['outcome' => 'uncertain', 'smtp_response' => null, 'error' => 'Connection lost after DATA'], 1);
        [, , , $request] = $this->setUpAgentRequest();
        $this->actingAs($this->owner());

        $this->postJson("/api/approvals/{$request->uuid}/approve", ['payload_hash' => $request->payload_hash, 'send_now' => true])->assertOk()
            ->assertJsonPath('data.status', 'uncertain');

        $this->postJson("/api/approvals/{$request->uuid}/send")->assertOk()->assertJsonPath('data.status', 'uncertain');
        $this->postJson("/api/approvals/{$request->uuid}/rearm", ['confirm_not_delivered' => false])->assertStatus(422);
        $this->assertSame('uncertain', $request->refresh()->status);

        $this->postJson("/api/approvals/{$request->uuid}/rearm", ['confirm_not_delivered' => true])->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_rejected_request_cannot_be_sent(): void
    {
        $this->mockSmtp([], 0);
        [, , , $request] = $this->setUpAgentRequest();
        $this->actingAs($this->owner());

        $this->postJson("/api/approvals/{$request->uuid}/reject", ['note' => 'No'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->postJson("/api/approvals/{$request->uuid}/approve", ['payload_hash' => $request->payload_hash])->assertStatus(422);
        $this->postJson("/api/approvals/{$request->uuid}/send")->assertStatus(422);
    }

    public function test_message_id_is_unique_per_request_at_the_database_level(): void
    {
        [, , , $request] = $this->setUpAgentRequest();

        $this->expectException(QueryException::class);
        $copy = $request->replicate(['uuid', 'idempotency_key']);
        $copy->uuid = (string) Str::uuid();
        $copy->idempotency_key = 'other-key-123456';
        $copy->save();
    }

    public function test_agent_html_is_sanitized_before_it_is_hashed(): void
    {
        [$agent, $token] = $this->agentWithToken();
        $account = $this->account();
        $this->grant($agent, $account, ['can_request_send']);

        $response = $this->mcpCall($token, 'request_email_send', [
            'account_id' => $account->uuid,
            'to' => ['recipient@example.net'],
            'subject' => 'Hello',
            'body_text' => 'Hello there',
            'body_html' => '<p>Hello</p><img src="https://tracker.example/p.gif?d=secret"><script>x()</script><div style="background:\\75rl(https://t.example/a)">x</div>',
            'idempotency_key' => 'req-html-0001-abc',
        ])->assertJsonPath('result.isError', false);

        $html = SendRequest::where('uuid', $response->json('result.structuredContent.request_id'))->firstOrFail()->payload['html'];
        $this->assertStringContainsString('<p>Hello</p>', $html);
        $this->assertStringNotContainsString('tracker.example', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('\\75rl', $html);
        $this->assertStringNotContainsString('url(', $html);
    }

    public function test_forwarding_attachments_requires_attachment_access(): void
    {
        [$agent, $token] = $this->agentWithToken();
        $account = $this->account();
        $this->grant($agent, $account, ['can_read', 'can_request_send']);

        $this->mcpCall($token, 'request_email_send', [
            'account_id' => $account->uuid,
            'mode' => 'forward',
            'source_folder' => 'INBOX',
            'source_uid' => 7,
            'include_attachments' => true,
            'to' => ['someone@example.net'],
            'idempotency_key' => 'req-fwd-0001-abc',
        ])->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', fn ($t) => str_contains($t, 'can_read_attachments'));
    }

    public function test_owner_sending_an_agent_draft_never_sends_its_hidden_html(): void
    {
        $this->mockSmtp(['outcome' => 'sent', 'smtp_response' => '250 OK', 'error' => null], 1);
        [$agent, $token] = $this->agentWithToken();
        $account = $this->account();
        $this->grant($agent, $account, ['can_draft']);

        $draftId = $this->mcpCall($token, 'create_email_draft', [
            'account_id' => $account->uuid,
            'to' => ['recipient@example.net'],
            'subject' => 'Draft',
            'body_text' => 'Visible text',
            'body_html' => '<p>Something else entirely</p>',
        ])->assertJsonPath('result.isError', false)->json('result.structuredContent.draft_id');

        $this->actingAs($this->owner())->postJson('/api/compose', [
            'account_id' => $account->uuid,
            'draft_id' => $draftId,
            'idempotency_key' => 'owner-draft-send-0001',
        ])->assertOk();

        $payload = SendRequest::latest('id')->firstOrFail()->payload;
        $this->assertNull($payload['html']);
        $this->assertStringContainsString('Visible text', $payload['text']);
    }
}
