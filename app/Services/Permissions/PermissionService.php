<?php

namespace App\Services\Permissions;

use App\Models\Agent;
use App\Models\AgentAccountPermission;
use App\Models\EmailAccount;
use App\Security\AuditLogger;
use Illuminate\Support\Facades\DB;

class PermissionService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Replace an agent's full permission set. Accounts not present are revoked.
     *
     * @param  array<int, array<string, mixed>>  $grants  each: account_id (uuid) + ability booleans + allowed_folders
     */
    public function sync(Agent $agent, array $grants): void
    {
        DB::transaction(function () use ($agent, $grants) {
            $keep = [];

            foreach ($grants as $grant) {
                $account = EmailAccount::where('uuid', $grant['account_id'])->firstOrFail();
                $values = [];
                foreach (AgentAccountPermission::ABILITIES as $ability) {
                    $values[$ability] = (bool) ($grant[$ability] ?? false);
                }

                // Send execution implies the request permission is meaningful; never allow execution alone.
                if ($values['can_execute_approved_send'] && ! $values['can_request_send']) {
                    $values['can_execute_approved_send'] = false;
                }

                $folders = $grant['allowed_folders'] ?? null;
                $values['allowed_folders'] = is_array($folders) && $folders !== []
                    ? array_values(array_unique(array_map(fn ($f) => mb_substr(trim((string) $f), 0, 200), $folders)))
                    : null;

                if (! in_array(true, array_intersect_key($values, array_flip(AgentAccountPermission::ABILITIES)), true)) {
                    continue;
                }

                AgentAccountPermission::updateOrCreate(
                    ['agent_id' => $agent->id, 'email_account_id' => $account->id],
                    $values,
                );
                $keep[] = $account->id;
            }

            AgentAccountPermission::where('agent_id', $agent->id)->whereNotIn('email_account_id', $keep)->delete();
        });

        $this->audit->owner('agent', 'permissions_updated', 'success', [
            'agent' => $agent->uuid,
            'accounts' => count($grants),
        ], severity: 'warning');
    }
}
