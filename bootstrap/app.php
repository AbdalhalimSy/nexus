<?php

use App\Http\Middleware\AuthenticateAgent;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // MCP runs outside the "web" group: no session, cookies or CSRF; bearer-token auth only.
            Route::middleware(['throttle:mcp', AuthenticateAgent::class, SecurityHeaders::class])
                ->group(base_path('routes/mcp.php'));

            Route::group([], base_path('routes/oauth_discovery.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [SecurityHeaders::class]);
        $middleware->redirectGuestsTo(fn (Request $request) => $request->expectsJson() ? null : '/login');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || $request->is('mcp')
                || $request->is('mcp/*')
                || $request->is('register')
                || $request->is('oauth/token')
                || $request->is('oauth/register')
                || $request->is('.well-known/oauth-protected-resource')
                || $request->is('.well-known/oauth-protected-resource/*')
                || $request->is('.well-known/oauth-authorization-server')
                || $request->is('.well-known/oauth-authorization-server/*')
                || $request->is('.well-known/openid-configuration')
                || $request->is('.well-known/openid-configuration/*')
                || $request->expectsJson(),
        );
        $exceptions->dontFlash(['password', 'password_confirmation', 'current_password', 'smtp_password', 'code']);
    })->create();
