<?php

namespace App\Security;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\EmailAccount;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

class AuditLogger
{
    /** Secret-bearing key fragments, matched case-insensitively as substrings. */
    private const REDACT = ['password', 'secret', 'token', 'authorization', 'credential', 'cookie'];

    /** Message content keys, matched exactly: bodies are never written to the audit log. */
    private const REDACT_EXACT = ['body', 'body_text', 'body_html', 'html', 'text', 'content', 'contents'];

    public function owner(string $category, string $action, string $outcome = 'success', array $context = [], ?EmailAccount $account = null, string $severity = 'info'): void
    {
        $this->write('owner', Auth::id(), null, $account, $category, $action, $outcome, $context, $severity);
    }

    public function agent(Agent $agent, string $category, string $action, string $outcome = 'success', array $context = [], ?EmailAccount $account = null, string $severity = 'info'): void
    {
        $this->write('agent', $agent->id, $agent, $account, $category, $action, $outcome, $context, $severity);
    }

    public function system(string $category, string $action, string $outcome = 'success', array $context = [], string $severity = 'info'): void
    {
        $this->write('system', null, null, null, $category, $action, $outcome, $context, $severity);
    }

    private function write(string $actorType, ?int $actorId, ?Agent $agent, ?EmailAccount $account, string $category, string $action, string $outcome, array $context, string $severity): void
    {
        try {
            $request = app()->runningInConsole() ? null : request();

            AuditLog::create([
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'agent_id' => $agent?->id,
                'email_account_id' => $account?->id,
                'category' => $category,
                'action' => $action,
                'outcome' => $outcome,
                'severity' => $severity,
                'ip_address' => $request?->ip(),
                'user_agent' => $request ? Str::limit((string) $request->userAgent(), 250, '') : null,
                'context' => $context === [] ? null : $this->sanitize($context),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function sanitize(array $context, int $depth = 0): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            $lower = strtolower((string) $key);
            if (in_array($lower, self::REDACT_EXACT, true)) {
                $clean[$key] = '[redacted]';

                continue;
            }
            foreach (self::REDACT as $needle) {
                if (str_contains($lower, $needle)) {
                    $clean[$key] = '[redacted]';

                    continue 2;
                }
            }

            if (is_array($value)) {
                $clean[$key] = $depth >= 3 ? '[nested]' : $this->sanitize($value, $depth + 1);
            } elseif (is_string($value)) {
                $clean[$key] = Str::limit($value, 300);
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            } else {
                $clean[$key] = get_debug_type($value);
            }
        }

        return $clean;
    }
}
