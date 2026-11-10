<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\EmailAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'category' => ['nullable', 'in:auth,account,agent,access,mail,send,security,system'],
            'outcome' => ['nullable', 'in:success,denied,failed'],
            'actor_type' => ['nullable', 'in:owner,agent,system'],
            'agent' => ['nullable', 'uuid'],
            'account' => ['nullable', 'uuid'],
            'q' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $logs = AuditLog::query()
            ->with('agent:id,uuid,name', 'emailAccount:id,uuid,email_address')
            ->when($filters['category'] ?? null, fn ($q, $v) => $q->where('category', $v))
            ->when($filters['outcome'] ?? null, fn ($q, $v) => $q->where('outcome', $v))
            ->when($filters['actor_type'] ?? null, fn ($q, $v) => $q->where('actor_type', $v))
            ->when($filters['agent'] ?? null, fn ($q, $v) => $q->where('agent_id', Agent::where('uuid', $v)->value('id')))
            ->when($filters['account'] ?? null, fn ($q, $v) => $q->where('email_account_id', EmailAccount::where('uuid', $v)->value('id')))
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where('action', 'like', '%'.addcslashes($v, '%_\\').'%'))
            ->latest('id')
            ->paginate(50);

        return response()->json([
            'data' => collect($logs->items())->map(fn (AuditLog $l) => self::present($l)),
            'meta' => ['page' => $logs->currentPage(), 'last_page' => $logs->lastPage(), 'total' => $logs->total()],
        ]);
    }

    public static function present(AuditLog $log): array
    {
        return [
            'id' => $log->id,
            'actor_type' => $log->actor_type,
            'agent' => $log->agent ? ['id' => $log->agent->uuid ?? null, 'name' => $log->agent->name] : null,
            'account' => $log->emailAccount?->email_address,
            'category' => $log->category,
            'action' => $log->action,
            'outcome' => $log->outcome,
            'severity' => $log->severity,
            'ip_address' => $log->ip_address,
            'context' => $log->context,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }
}
