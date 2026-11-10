<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\AgentToken;
use Illuminate\Support\Str;

class AgentAuthenticator
{
    public function authenticate(?string $bearer): ?AgentToken
    {
        $prefix = (string) config('nexus.tokens.prefix');

        if (! is_string($bearer) || ! str_starts_with($bearer, $prefix) || strlen($bearer) !== strlen($prefix) + 48) {
            return null;
        }

        $token = AgentToken::query()
            ->where('token_hash', hash('sha256', $bearer))
            ->with('agent')
            ->first();

        if (! $token || ! $token->isValid() || ! $token->agent instanceof Agent || ! $token->agent->isActive()) {
            return null;
        }

        return $token;
    }

    public function touch(AgentToken $token, string $ip, ?string $client): void
    {
        // Throttle writes: at most once per minute per token.
        if ($token->last_used_at && $token->last_used_at->gt(now()->subMinute())) {
            return;
        }

        $token->forceFill(['last_used_at' => now()])->saveQuietly();
        $token->agent->forceFill([
            'last_used_at' => now(),
            'last_ip' => $ip,
            'last_client' => $client ? Str::limit($client, 190, '') : null,
        ])->saveQuietly();
    }
}
