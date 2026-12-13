<?php

namespace App\Providers;

use App\Security\HostGuard;
use App\Services\MCP\AgentContext;
use App\Services\SettingsService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(AgentContext::class);
        $this->app->scoped(SettingsService::class);
        $this->app->singleton(HostGuard::class);
    }

    public function boot(): void
    {
        if ($this->app->isProduction()) {
            URL::forceHttps();
        }

        RateLimiter::for('mcp', function (Request $request) {
            $token = (string) $request->bearerToken();
            $key = $token !== '' ? 'tok:'.substr(hash('sha256', $token), 0, 24) : 'ip:'.$request->ip();

            return Limit::perMinute((int) config('nexus.mcp.rate_limit_per_minute'))->by($key);
        });

        RateLimiter::for('dashboard', fn (Request $request) => Limit::perMinute(240)->by('u:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('oauth', fn (Request $request) => Limit::perMinute(30)->by('oauth:'.$request->ip()));
        RateLimiter::for('oauth-register', fn (Request $request) => [Limit::perMinute(10)->by('oreg:'.$request->ip()), Limit::perHour(20)->by('oreg-h:'.$request->ip())]);

        RateLimiter::for('mail-ops', fn (Request $request) => Limit::perMinute(60)->by('mail:'.($request->user()?->id ?? $request->ip())));
    }
}
