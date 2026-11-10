<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Models\AgentAccountPermission;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class ListEmailAccounts extends McpTool
{
    public function __construct(private readonly AccessGuard $guard) {}

    public function name(): string
    {
        return 'list_email_accounts';
    }

    public function title(): string
    {
        return 'List email accounts';
    }

    public function description(): string
    {
        return 'List the email accounts this agent is authorized to use, with the permissions granted on each. Use the returned account_id in other tools.';
    }

    protected function properties(): array
    {
        return [];
    }

    public function annotations(): ToolAnnotations
    {
        return self::readOnly($this->title());
    }

    public function handle(array $args, Agent $agent): array
    {
        return [
            'accounts' => $this->guard->permittedAccounts($agent)->map(fn (AgentAccountPermission $p) => self::presentAccount($p))->values()->all(),
        ];
    }

    public static function presentAccount(AgentAccountPermission $p): array
    {
        $a = $p->emailAccount;

        return [
            'account_id' => $a->uuid,
            'name' => $a->name,
            'email_address' => $a->email_address,
            'provider' => $a->provider,
            'status' => $a->status,
            'read_only' => $a->isReadOnly(),
            'sending_disabled' => $a->sendingDisabled(),
            'permissions' => collect(AgentAccountPermission::ABILITIES)->mapWithKeys(fn ($ab) => [substr($ab, 4) => (bool) $p->{$ab}])->all(),
            'allowed_folders' => $p->allowed_folders,
        ];
    }
}
