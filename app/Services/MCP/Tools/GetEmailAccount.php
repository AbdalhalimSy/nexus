<?php

namespace App\Services\MCP\Tools;

use App\Models\Agent;
use App\Models\AgentAccountPermission;
use App\Services\MCP\McpTool;
use App\Services\Permissions\AccessDeniedException;
use App\Services\Permissions\AccessGuard;
use Mcp\Schema\ToolAnnotations;

class GetEmailAccount extends McpTool
{
    public function __construct(private readonly AccessGuard $guard) {}

    public function name(): string
    {
        return 'get_email_account';
    }

    public function title(): string
    {
        return 'Get email account';
    }

    public function description(): string
    {
        return 'Get details and granted permissions for one authorized email account. Never returns credentials.';
    }

    protected function properties(): array
    {
        return ['account_id' => self::accountIdProp()];
    }

    protected function required(): array
    {
        return ['account_id'];
    }

    public function annotations(): ToolAnnotations
    {
        return self::readOnly($this->title());
    }

    public function handle(array $args, Agent $agent): array
    {
        $permission = $this->guard->permittedAccounts($agent)
            ->first(fn (AgentAccountPermission $p) => $p->emailAccount->uuid === ($args['account_id'] ?? null));

        if (! $permission) {
            throw new AccessDeniedException(AccessGuard::NOT_FOUND);
        }

        $account = $permission->emailAccount;

        return ListEmailAccounts::presentAccount($permission) + [
            'capabilities' => $account->capabilities ?? [],
            'imap_health' => $account->imap_health,
            'smtp_health' => $account->smtp_health,
        ];
    }
}
