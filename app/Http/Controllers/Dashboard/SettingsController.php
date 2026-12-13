<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Security\AuditLogger;
use App\Security\TwoFactor;
use App\Services\Email\Providers\ProviderRegistry;
use App\Services\MCP\McpServerFactory;
use App\Services\SettingsService;
use Composer\InstalledVersions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class SettingsController extends Controller
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly TwoFactor $twoFactor,
    ) {}

    public function show(ProviderRegistry $providers): JsonResponse
    {
        return response()->json([
            'settings' => $this->settings->all(),
            'system' => [
                'app_url' => config('app.url'),
                'environment' => app()->environment(),
                'debug' => (bool) config('app.debug'),
                'php_version' => PHP_VERSION,
                'laravel_version' => app()->version(),
                'mcp_sdk_version' => InstalledVersions::getPrettyVersion('mcp/sdk'),
                'session_secure_cookie' => (bool) config('session.secure'),
                'session_encrypt' => (bool) config('session.encrypt'),
                'session_lifetime_minutes' => (int) config('session.lifetime'),
                'mail_timeout_seconds' => (int) config('nexus.mail.timeout'),
                'max_attachment_bytes' => (int) config('nexus.mail.max_attachment_bytes'),
                'allow_private_mail_hosts' => config('nexus.mail.allow_private_hosts') && ! app()->isProduction(),
                'providers' => $providers->describe(),
            ],
            'mcp' => [
                'url' => url(config('nexus.mcp.path')),
                'transport' => 'Streamable HTTP (POST; JSON responses). Standalone GET SSE stream not offered.',
                'auth' => $this->settings->get('mcp_oauth_enabled') ? 'Authorization: Bearer <agent token>, or OAuth 2.1 sign-in (PKCE)' : 'Authorization: Bearer <agent token>',
                'oauth_metadata_url' => $this->settings->get('mcp_oauth_enabled') ? rtrim((string) config('app.url'), '/').'/.well-known/oauth-protected-resource' : null,
                'protocol_versions' => ['2025-03-26', '2025-06-18', '2025-11-25', '2026-07-28 (stateless)'],
                'session_storage' => 'MySQL (database cache store), per-agent namespace',
                'rate_limit_per_minute' => (int) config('nexus.mcp.rate_limit_per_minute'),
                'allowed_hosts' => config('nexus.mcp.allowed_hosts'),
                'instructions' => McpServerFactory::INSTRUCTIONS,
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mcp_enabled' => ['sometimes', 'boolean'],
            'mcp_oauth_enabled' => ['sometimes', 'boolean'],
            'approval_expire_hours' => ['sometimes', 'integer', 'min:1', 'max:720'],
            'agent_attachment_max_bytes' => ['sometimes', 'integer', 'min:0', 'max:'.config('nexus.mail.max_attachment_bytes')],
            'block_remote_images' => ['sometimes', 'boolean'],
            'token_default_expiry_days' => ['sometimes', 'integer', 'min:0', 'max:730'],
            'audit_retention_days' => ['sometimes', 'integer', 'min:30', 'max:3650'],
        ]);

        $all = $this->settings->update($data);
        $this->audit->owner('security', 'settings_updated', 'success', ['keys' => array_keys($data)], severity: 'warning');

        return response()->json(['settings' => $all]);
    }

    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(12)->letters()->numbers()->uncompromised(0)],
        ]);

        $user = $request->user();
        $user->password = $data['password'];
        $user->save();

        // Invalidate every other session after a password change.
        DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
        $request->session()->regenerate();
        $this->audit->owner('auth', 'password_changed', 'success', severity: 'warning');

        return response()->json(['ok' => true]);
    }

    public function sessions(Request $request): JsonResponse
    {
        $current = $request->session()->getId();

        return response()->json(['data' => DB::table('sessions')
            ->where('user_id', $request->user()->id)
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn ($s) => [
                'id' => hash('sha256', $s->id),
                'ip_address' => $s->ip_address,
                'user_agent' => Str::limit((string) $s->user_agent, 160),
                'last_activity' => date(DATE_ATOM, (int) $s->last_activity),
                'current' => hash_equals($s->id, $current),
            ])]);
    }

    public function revokeSession(Request $request, string $id): JsonResponse
    {
        $current = $request->session()->getId();
        $target = DB::table('sessions')->where('user_id', $request->user()->id)->pluck('id')
            ->first(fn ($sid) => hash_equals(hash('sha256', $sid), $id) && $sid !== $current);

        if ($target) {
            DB::table('sessions')->where('id', $target)->delete();
            $this->audit->owner('auth', 'session_revoked', 'success', severity: 'warning');
        }

        return response()->json(['revoked' => (bool) $target]);
    }

    public function revokeOtherSessions(Request $request): JsonResponse
    {
        $count = DB::table('sessions')->where('user_id', $request->user()->id)->where('id', '!=', $request->session()->getId())->delete();
        $this->audit->owner('auth', 'sessions_revoked', 'success', ['count' => $count], severity: 'warning');

        return response()->json(['revoked' => $count]);
    }

    public function enableTwoFactor(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $user = $request->user();

        if ($user->hasTwoFactorEnabled()) {
            throw ValidationException::withMessages(['password' => 'Two-factor authentication is already enabled.']);
        }

        $secret = $this->twoFactor->generateSecret();
        $user->two_factor_secret = $secret;
        $user->two_factor_confirmed_at = null;
        $user->save();

        return response()->json(['secret' => $secret, 'otpauth_uri' => $this->twoFactor->otpauthUri($user, $secret)]);
    }

    public function confirmTwoFactor(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $user = $request->user();

        if (! $user->two_factor_secret || ! $this->twoFactor->verifySecret($user->two_factor_secret, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'Invalid code. Check your authenticator app time and try again.']);
        }

        $codes = $this->twoFactor->generateRecoveryCodes();
        $user->two_factor_confirmed_at = now();
        $user->two_factor_recovery_codes = $codes;
        $user->save();
        $this->audit->owner('auth', 'two_factor_enabled', 'success', severity: 'warning');

        return response()->json(['recovery_codes' => $codes]);
    }

    public function disableTwoFactor(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $user = $request->user();
        $user->two_factor_secret = null;
        $user->two_factor_recovery_codes = null;
        $user->two_factor_confirmed_at = null;
        $user->save();
        $this->audit->owner('auth', 'two_factor_disabled', 'success', severity: 'critical');

        return response()->json(['ok' => true]);
    }
}
