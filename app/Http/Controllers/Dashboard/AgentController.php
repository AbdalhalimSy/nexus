<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentAccountPermission;
use App\Models\AgentToken;
use App\Models\AuditLog;
use App\Models\EmailAccount;
use App\Services\Agents\AgentService;
use App\Services\Permissions\PermissionService;
use App\Services\Permissions\AccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AgentController extends Controller
{
    public function __construct(
        private readonly AgentService $agents,
        private readonly PermissionService $permissions,
    ) {}

    public function index(): JsonResponse
    {
        $agents = Agent::withCount(['permissions', 'tokens as active_tokens_count' => fn ($q) => $q->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))])
            ->orderBy('name')->get();

        return response()->json(['data' => $agents->map(fn (Agent $a) => $this->present($a) + [
            'accounts_count' => $a->permissions_count,
            'active_tokens_count' => $a->active_tokens_count,
        ])]);
    }

    public function show(Agent $agent): JsonResponse
    {
        $agent->load(['tokens' => fn ($q) => $q->latest(), 'permissions.emailAccount']);

        return response()->json(['data' => $this->present($agent) + [
            'tokens' => $agent->tokens->map(fn (AgentToken $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'prefix' => $t->token_prefix,
                'expires_at' => $t->expires_at?->toIso8601String(),
                'last_used_at' => $t->last_used_at?->toIso8601String(),
                'revoked_at' => $t->revoked_at?->toIso8601String(),
                'valid' => $t->isValid(),
                'created_at' => $t->created_at?->toIso8601String(),
            ]),
            'permissions' => $agent->permissions->map(fn (AgentAccountPermission $p) => $this->presentPermission($p)),
            'recent_activity' => AuditLog::where('agent_id', $agent->id)->latest('id')->limit(15)->get()->map(fn ($l) => AuditLogController::present($l)),
            'mcp_url' => url(config('nexus.mcp.path')),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules() + [
            'expires_in_days' => ['nullable', 'integer', 'min:0', 'max:730'],
        ]);
        $agent = $this->agents->create($data);
        $issued = $this->agents->issueToken($agent, 'initial', $data['expires_in_days'] ?? null);

        return response()->json(['data' => $this->present($agent), 'token' => $issued['token']], 201);
    }

    public function update(Request $request, Agent $agent): JsonResponse
    {
        $agent = $this->agents->update($agent, $request->validate($this->rules(partial: true)));

        return response()->json(['data' => $this->present($agent)]);
    }

    public function permissions(Request $request, Agent $agent): JsonResponse
    {
        $rules = [
            'grants' => ['present', 'array', 'max:200'],
            'grants.*.account_id' => ['required', 'uuid', 'exists:email_accounts,uuid', 'distinct'],
            'grants.*.allowed_folders' => ['nullable', 'array', 'max:50'],
            'grants.*.allowed_folders.*' => ['string', 'max:200', 'not_regex:/[\x00-\x1F]/'],
        ];
        foreach (AgentAccountPermission::ABILITIES as $ability) {
            $rules['grants.*.'.$ability] = ['boolean'];
        }

        $this->permissions->sync($agent, $request->validate($rules)['grants']);

        return $this->show($agent->refresh());
    }

    public function status(Request $request, Agent $agent): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:active,suspended,revoked']]);
        if ($agent->status === 'revoked') {
            return response()->json(['message' => 'A revoked agent cannot be reactivated. Create a new agent.'], 422);
        }
        $this->agents->setStatus($agent, $data['status']);

        return response()->json(['data' => $this->present($agent->refresh())]);
    }

    public function issueToken(Request $request, Agent $agent): JsonResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'expires_in_days' => ['nullable', 'integer', 'min:0', 'max:730'],
        ]);
        if ($agent->status === 'revoked') {
            return response()->json(['message' => 'Cannot issue credentials to a revoked agent.'], 422);
        }
        $issued = $this->agents->issueToken($agent, $data['name'] ?? 'manual', $data['expires_in_days'] ?? null);

        return response()->json(['token' => $issued['token'], 'prefix' => $issued['model']->token_prefix]);
    }

    public function rotate(Request $request, Agent $agent): JsonResponse
    {
        $data = $request->validate(['expires_in_days' => ['nullable', 'integer', 'min:0', 'max:730']]);
        if ($agent->status === 'revoked') {
            return response()->json(['message' => 'Cannot rotate credentials of a revoked agent.'], 422);
        }
        $issued = $this->agents->rotate($agent, $data['expires_in_days'] ?? null);

        return response()->json(['token' => $issued['token'], 'prefix' => $issued['model']->token_prefix]);
    }

    public function revokeToken(Agent $agent, int $token): JsonResponse
    {
        $model = $agent->tokens()->whereKey($token)->firstOrFail();
        $this->agents->revokeToken($model);

        return response()->json(['revoked' => true]);
    }

    public function destroyToken(Agent $agent, int $token): JsonResponse
    {
        $model = $agent->tokens()->whereKey($token)->firstOrFail();
        if ($model->revoked_at === null) {
            return response()->json(['message' => 'Revoke the credential before deleting it.'], 422);
        }
        $this->agents->deleteRevokedToken($model);

        return response()->json(['deleted' => true]);
    }

    public function destroy(Request $request, Agent $agent): JsonResponse
    {
        $request->validate(['confirm' => ['required', 'in:'.$agent->name]]);
        $this->agents->delete($agent);

        return response()->json(['deleted' => true]);
    }

    /** Agents × accounts permission matrix for the Permissions page. */
    public function matrix(): JsonResponse
    {
        $accounts = EmailAccount::orderBy('name')->get(['id', 'uuid', 'name', 'email_address', 'status', 'restrictions']);
        $agents = Agent::with('permissions')->where('status', '!=', 'revoked')->orderBy('name')->get();

        return response()->json([
            'abilities' => AgentAccountPermission::ABILITIES,
            'accounts' => $accounts->map(fn ($a) => ['id' => $a->uuid, 'name' => $a->name, 'email_address' => $a->email_address, 'status' => $a->status, 'read_only' => $a->isReadOnly(), 'sending_disabled' => $a->sendingDisabled()]),
            'agents' => $agents->map(fn (Agent $agent) => $this->present($agent) + [
                'permissions' => $agent->permissions->map(fn ($p) => $this->presentPermission($p, $accounts->firstWhere('id', $p->email_account_id)?->uuid)),
            ]),
        ]);
    }

    private function rules(bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'client_type' => ['nullable', Rule::in(['claude', 'codex', 'grok', 'cursor', 'chatgpt', 'other'])],
        ];
    }

    private function present(Agent $agent): array
    {
        return [
            'id' => $agent->uuid,
            'name' => $agent->name,
            'description' => $agent->description,
            'client_type' => $agent->client_type,
            'status' => $agent->status,
            'last_used_at' => $agent->last_used_at?->toIso8601String(),
            'last_ip' => $agent->last_ip,
            'last_client' => $agent->last_client,
            'created_at' => $agent->created_at?->toIso8601String(),
        ];
    }

    private function presentPermission(AgentAccountPermission $p, ?string $accountUuid = null): array
    {
        $data = ['account_id' => $accountUuid ?? $p->emailAccount?->uuid, 'allowed_folders' => $p->allowed_folders];
        foreach (AgentAccountPermission::ABILITIES as $ability) {
            $data[$ability] = (bool) $p->{$ability};
        }
        if ($p->relationLoaded('emailAccount') && $p->emailAccount) {
            $data['account_name'] = $p->emailAccount->name;
            $data['account_email'] = $p->emailAccount->email_address;
        }

        return $data;
    }
}
