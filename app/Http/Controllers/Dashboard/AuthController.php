<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\AuditLogger;
use App\Security\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly TwoFactor $twoFactor) {}

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'authenticated' => (bool) $user,
            'two_factor_pending' => ! $user && $request->session()->has('login.pending_user'),
            'user' => $user ? $this->present($user) : null,
            'app' => ['name' => config('nexus.name'), 'version' => config('nexus.version'), 'mcp_url' => url(config('nexus.mcp.path'))],
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:500'],
        ]);

        $key = 'login:'.Str::lower($data['email']).'|'.$request->ip();
        $ipKey = 'login-ip:'.$request->ip();
        foreach ([$key => 5, $ipKey => 20] as $limiterKey => $maxAttempts) {
            if (RateLimiter::tooManyAttempts($limiterKey, $maxAttempts)) {
                throw ValidationException::withMessages(['email' => 'Too many attempts. Try again in '.RateLimiter::availableIn($limiterKey).' seconds.']);
            }
        }

        $user = User::where('email', Str::lower($data['email']))->first();

        // Constant-time-ish: always perform a hash check.
        $valid = $user ? Hash::check($data['password'], $user->password) : Hash::check($data['password'], '$2y$12$'.str_repeat('a', 53));

        if (! $user || ! $valid) {
            RateLimiter::hit($key, 300);
            RateLimiter::hit($ipKey, 900);
            $this->audit->system('auth', 'login_failed', 'denied', ['email' => Str::lower($data['email'])], 'warning');
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        RateLimiter::clear($key);

        if ($user->hasTwoFactorEnabled()) {
            $request->session()->regenerate();
            $request->session()->put('login.pending_user', ['id' => $user->id, 'expires' => now()->addMinutes(5)->timestamp]);

            return response()->json(['two_factor' => true]);
        }

        return $this->complete($request, $user);
    }

    public function twoFactor(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:10'],
            'recovery_code' => ['nullable', 'string', 'max:40'],
        ]);

        $pending = $request->session()->get('login.pending_user');
        if (! $pending || $pending['expires'] < time()) {
            $request->session()->forget('login.pending_user');
            throw ValidationException::withMessages(['code' => 'Your login session expired. Sign in again.']);
        }

        $key = 'two-factor:'.$pending['id'];
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['code' => 'Too many attempts. Try again later.']);
        }

        $user = User::findOrFail($pending['id']);
        $ok = false;

        if (! empty($data['code'])) {
            $ok = $this->twoFactor->verify($user, $data['code']);
        } elseif (! empty($data['recovery_code'])) {
            $ok = $this->twoFactor->useRecoveryCode($user, $data['recovery_code']);
        }

        if (! $ok) {
            RateLimiter::hit($key, 300);
            $this->audit->system('auth', 'two_factor_failed', 'denied', ['user' => $user->id], 'warning');
            throw ValidationException::withMessages(['code' => 'Invalid authentication code.']);
        }

        RateLimiter::clear($key);
        $request->session()->forget('login.pending_user');

        return $this->complete($request, $user);
    }

    private function complete(Request $request, User $user): JsonResponse
    {
        Auth::login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();
        $this->audit->owner('auth', 'login', 'success');

        return response()->json(['authenticated' => true, 'user' => $this->present($user)]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->audit->owner('auth', 'logout');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['authenticated' => false]);
    }

    private function present(User $user): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
        ];
    }
}
