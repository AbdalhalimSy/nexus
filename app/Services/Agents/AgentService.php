<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\AgentToken;
use App\Security\AuditLogger;
use App\Services\OAuth\McpOAuthServer;
use App\Services\SettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AgentService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SettingsService $settings,
    ) {}

    public function create(array $data): Agent
    {
        $agent = Agent::create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'client_type' => $data['client_type'] ?? null,
        ]);
        $agent->status = 'active';
        $agent->save();

        $this->audit->owner('agent', 'agent_created', 'success', ['agent' => $agent->uuid, 'name' => $agent->name]);

        return $agent;
    }

    public function update(Agent $agent, array $data): Agent
    {
        $agent->fill(array_intersect_key($data, array_flip(['name', 'description', 'client_type'])))->save();
        $this->audit->owner('agent', 'agent_updated', 'success', ['agent' => $agent->uuid]);

        return $agent;
    }

    /**
     * Issue a new credential. The plaintext token is returned once and never stored.
     *
     * @return array{token: string, model: AgentToken}
     */
    public function issueToken(Agent $agent, string $name = 'default', ?int $expiresInDays = null): array
    {
        if ($agent->status === 'revoked') {
            throw new \RuntimeException('Cannot issue credentials to a revoked agent.');
        }

        $expiresInDays ??= (int) $this->settings->get('token_default_expiry_days');
        $plain = config('nexus.tokens.prefix').Str::random(48);

        $token = $agent->tokens()->create([
            'name' => mb_substr($name, 0, 120) ?: 'default',
            'token_prefix' => substr($plain, 0, 12),
            'token_hash' => hash('sha256', $plain),
            'expires_at' => $expiresInDays > 0 ? now()->addDays($expiresInDays) : null,
        ]);

        $this->audit->owner('agent', 'token_issued', 'success', ['agent' => $agent->uuid, 'token_prefix' => $token->token_prefix, 'expires_at' => $token->expires_at?->toIso8601String()], severity: 'warning');

        return ['token' => $plain, 'model' => $token];
    }

    /**
     * Revoke all active tokens and issue a fresh one.
     *
     * @return array{token: string, model: AgentToken}
     */
    public function rotate(Agent $agent, ?int $expiresInDays = null): array
    {
        return DB::transaction(function () use ($agent, $expiresInDays) {
            $agent->tokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $this->audit->owner('agent', 'tokens_rotated', 'success', ['agent' => $agent->uuid], severity: 'warning');

            return $this->issueToken($agent, 'rotated '.now()->format('Y-m-d H:i'), $expiresInDays);
        });
    }

    public function revokeToken(AgentToken $token): void
    {
        $token->forceFill(['revoked_at' => now()])->save();
        app(McpOAuthServer::class)->revokeForAccessToken($token);
        $this->audit->owner('agent', 'token_revoked', 'success', ['agent' => $token->agent->uuid, 'token_prefix' => $token->token_prefix], severity: 'warning');
    }

    public function deleteRevokedToken(AgentToken $token): void
    {
        if ($token->revoked_at === null) {
            throw new \RuntimeException('A live credential must be revoked before it can be deleted.');
        }

        $context = ['agent' => $token->agent->uuid, 'token_prefix' => $token->token_prefix];
        $token->delete();
        $this->audit->owner('agent', 'token_deleted', 'success', $context, severity: 'warning');
    }

    public function setStatus(Agent $agent, string $status): void
    {
        DB::transaction(function () use ($agent, $status) {
            $agent->status = $status;
            $agent->revoked_at = $status === 'revoked' ? now() : null;
            $agent->save();

            if ($status === 'revoked') {
                $agent->tokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
                // Pending requests from a revoked agent must not be approvable.
                $agent->sendRequests()->whereIn('status', ['pending', 'approved'])->update(['status' => 'cancelled', 'decision_note' => 'Agent revoked']);
            }
        });

        $this->audit->owner('agent', 'agent_'.$status, 'success', ['agent' => $agent->uuid], severity: 'warning');
    }

    public function delete(Agent $agent): void
    {
        $this->setStatus($agent, 'revoked');
        $uuid = $agent->uuid;
        $agent->delete();
        $this->audit->owner('agent', 'agent_deleted', 'success', ['agent' => $uuid], severity: 'warning');
    }
}
