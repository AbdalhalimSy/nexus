<?php

namespace App\Services\Permissions;

use App\Models\Agent;
use App\Models\AgentAccountPermission;
use App\Models\EmailAccount;
use App\Security\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Single enforcement point for agent → email account authorization.
 * Default deny: an agent can only see accounts with an explicit permission row,
 * and each operation requires its specific ability flag.
 */
class AccessGuard
{
    public const NOT_FOUND = 'Email account not found or not permitted for this agent.';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array{0: EmailAccount, 1: AgentAccountPermission}
     */
    public function authorize(Agent $agent, mixed $accountId, string $ability, ?string $folder = null): array
    {
        if (! in_array($ability, AgentAccountPermission::ABILITIES, true)) {
            throw new AccessDeniedException('Unknown permission.');
        }

        if (! is_string($accountId) || ! Str::isUuid($accountId)) {
            $this->deny($agent, null, $ability, 'invalid_account_id');
            throw new AccessDeniedException(self::NOT_FOUND);
        }

        $permission = AgentAccountPermission::query()
            ->where('agent_id', $agent->id)
            ->whereHas('emailAccount', fn ($q) => $q->where('uuid', $accountId))
            ->with('emailAccount')
            ->first();

        if (! $permission) {
            $this->deny($agent, null, $ability, 'no_permission_row', ['account_ref' => $accountId]);
            throw new AccessDeniedException(self::NOT_FOUND);
        }

        $account = $permission->emailAccount;

        if (! $permission->{$ability}) {
            $this->deny($agent, $account, $ability, 'ability_not_granted');
            throw new AccessDeniedException("This agent lacks the '{$ability}' permission for this account.");
        }

        if ($account->status !== 'active') {
            throw new AccessDeniedException('This email account is not active.');
        }

        if ($account->isReadOnly() && in_array($ability, ['can_draft', 'can_request_send', 'can_execute_approved_send', 'can_mark', 'can_move'], true)) {
            $this->deny($agent, $account, $ability, 'account_read_only');
            throw new AccessDeniedException('This email account is restricted to read-only access.');
        }

        if ($account->sendingDisabled() && in_array($ability, ['can_request_send', 'can_execute_approved_send'], true)) {
            $this->deny($agent, $account, $ability, 'sending_disabled');
            throw new AccessDeniedException('Sending is disabled for this email account.');
        }

        if ($folder !== null && ! $permission->allowsFolder($folder)) {
            $this->deny($agent, $account, $ability, 'folder_not_allowed', ['folder' => $folder]);
            throw new AccessDeniedException('This agent is not permitted to access that folder.');
        }

        return [$account, $permission];
    }

    /**
     * Accounts the agent can see at all (any permission row), optionally requiring an ability.
     *
     * @return Collection<int, AgentAccountPermission>
     */
    public function permittedAccounts(Agent $agent, ?string $ability = null): Collection
    {
        return AgentAccountPermission::query()
            ->where('agent_id', $agent->id)
            ->when($ability, fn ($q) => $q->where($ability, true))
            ->whereHas('emailAccount', fn ($q) => $q->where('status', 'active'))
            ->with('emailAccount')
            ->get();
    }

    private function deny(Agent $agent, ?EmailAccount $account, string $ability, string $reason, array $context = []): void
    {
        $this->audit->agent($agent, 'access', 'permission_denied', 'denied', ['ability' => $ability, 'reason' => $reason] + $context, $account, 'warning');
    }
}
