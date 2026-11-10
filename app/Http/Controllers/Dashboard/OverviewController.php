<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\EmailAccount;
use App\Models\SendRequest;
use App\Services\Approvals\SendRequestService;
use App\Services\Email\AccountService;
use Illuminate\Http\JsonResponse;

class OverviewController extends Controller
{
    public function __invoke(AccountService $accounts, SendRequestService $requests): JsonResponse
    {
        $requests->sweep();

        $accountList = EmailAccount::orderBy('name')->get();
        $activeSince = now()->subDays(7);

        return response()->json([
            'stats' => [
                'accounts_total' => $accountList->count(),
                'accounts_healthy' => $accountList->where('imap_health', 'ok')->where('status', 'active')->count(),
                'accounts_error' => $accountList->filter(fn ($a) => $a->imap_health === 'error' || $a->smtp_health === 'error')->count(),
                'agents_active' => Agent::where('status', 'active')->count(),
                'agents_recent' => Agent::where('status', 'active')->where('last_used_at', '>=', $activeSince)->count(),
                'approvals_pending' => SendRequest::where('status', 'pending')->count(),
                'sends_uncertain' => SendRequest::where('status', 'uncertain')->count(),
                'sent_7d' => SendRequest::where('status', 'sent')->where('sent_at', '>=', $activeSince)->count(),
                'denied_24h' => AuditLog::where('outcome', 'denied')->where('created_at', '>=', now()->subDay())->count(),
            ],
            'accounts' => $accountList->map(fn ($a) => $accounts->present($a))->values(),
            'pending_approvals' => SendRequest::with('agent:id,name', 'emailAccount:id,email_address')
                ->where('status', 'pending')->latest()->limit(5)->get()
                ->map(fn (SendRequest $r) => [
                    'id' => $r->uuid,
                    'summary' => $r->summary,
                    'agent' => $r->agent?->name,
                    'account' => $r->emailAccount?->email_address,
                    'created_at' => $r->created_at?->toIso8601String(),
                ]),
            'recent_activity' => AuditLog::with('agent:id,name')->latest('id')->limit(12)->get()->map(fn (AuditLog $l) => AuditLogController::present($l)),
            'security_alerts' => AuditLog::with('agent:id,name')
                ->where(fn ($q) => $q->whereIn('severity', ['warning', 'critical'])->whereIn('outcome', ['denied', 'failed']))
                ->where('created_at', '>=', now()->subDays(7))
                ->latest('id')->limit(8)->get()->map(fn (AuditLog $l) => AuditLogController::present($l)),
        ]);
    }
}
