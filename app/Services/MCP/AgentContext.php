<?php

namespace App\Services\MCP;

use App\Models\Agent;
use App\Models\AgentToken;
use RuntimeException;

/**
 * Request-scoped holder of the authenticated agent for the current MCP request.
 */
class AgentContext
{
    private ?AgentToken $token = null;

    public function set(AgentToken $token): void
    {
        $this->token = $token;
    }

    public function agent(): Agent
    {
        return $this->token?->agent ?? throw new RuntimeException('No authenticated agent in context.');
    }

    public function token(): AgentToken
    {
        return $this->token ?? throw new RuntimeException('No authenticated agent in context.');
    }

    public function has(): bool
    {
        return $this->token !== null;
    }
}
