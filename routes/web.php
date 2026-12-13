<?php

use App\Http\Controllers\Dashboard\AccountController;
use App\Http\Controllers\Dashboard\AgentController;
use App\Http\Controllers\Dashboard\ApprovalController;
use App\Http\Controllers\Dashboard\AuditLogController;
use App\Http\Controllers\Dashboard\AuthController;
use App\Http\Controllers\Dashboard\ComposeController;
use App\Http\Controllers\Dashboard\DraftController;
use App\Http\Controllers\Dashboard\MailboxController;
use App\Http\Controllers\Dashboard\OAuthConsentController;
use App\Http\Controllers\Dashboard\OAuthController;
use App\Http\Controllers\Dashboard\OverviewController;
use App\Http\Controllers\Dashboard\SettingsController;
use App\Http\Controllers\McpOAuthController;
use Illuminate\Support\Facades\Route;

/*
| Dashboard JSON API — session-authenticated, CSRF-protected ("web" group).
| There is no registration route: the single owner is created with `php artisan nexus:owner`.
*/
Route::prefix('api')->middleware('throttle:dashboard')->group(function () {
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/login', [AuthController::class, 'login']);
    Route::post('auth/two-factor', [AuthController::class, 'twoFactor']);

    Route::middleware('auth')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);

        Route::get('overview', OverviewController::class);

        Route::get('providers', [AccountController::class, 'providers']);
        Route::get('accounts', [AccountController::class, 'index']);
        Route::post('accounts', [AccountController::class, 'store']);
        Route::get('accounts/{account:uuid}', [AccountController::class, 'show']);
        Route::put('accounts/{account:uuid}', [AccountController::class, 'update']);
        Route::post('accounts/{account:uuid}/disconnect', [AccountController::class, 'disconnect']);
        Route::post('accounts/{account:uuid}/enable', [AccountController::class, 'enable']);
        Route::delete('accounts/{account:uuid}', [AccountController::class, 'destroy']);

        Route::middleware('throttle:mail-ops')->group(function () {
            Route::post('accounts/{account:uuid}/test-imap', [AccountController::class, 'testImap']);
            Route::post('accounts/{account:uuid}/test-smtp', [AccountController::class, 'testSmtp']);

            Route::get('mail/unified', [MailboxController::class, 'unified']);
            Route::get('mail/{account:uuid}/folders', [MailboxController::class, 'folders']);
            Route::get('mail/{account:uuid}/messages', [MailboxController::class, 'messages']);
            Route::get('mail/{account:uuid}/message', [MailboxController::class, 'show']);
            Route::get('mail/{account:uuid}/thread', [MailboxController::class, 'thread']);
            Route::get('mail/{account:uuid}/attachment', [MailboxController::class, 'attachment']);
            Route::post('mail/{account:uuid}/flags', [MailboxController::class, 'flags']);
            Route::post('mail/{account:uuid}/move', [MailboxController::class, 'move']);
            Route::post('compose', [ComposeController::class, 'send']);
        });

        Route::get('drafts', [DraftController::class, 'index']);
        Route::post('drafts', [DraftController::class, 'store']);
        Route::put('drafts/{draft:uuid}', [DraftController::class, 'update']);
        Route::delete('drafts/{draft:uuid}', [DraftController::class, 'destroy']);

        Route::get('agents', [AgentController::class, 'index']);
        Route::post('agents', [AgentController::class, 'store']);
        Route::get('agents/{agent:uuid}', [AgentController::class, 'show']);
        Route::put('agents/{agent:uuid}', [AgentController::class, 'update']);
        Route::put('agents/{agent:uuid}/permissions', [AgentController::class, 'permissions']);
        Route::post('agents/{agent:uuid}/status', [AgentController::class, 'status']);
        Route::post('agents/{agent:uuid}/tokens', [AgentController::class, 'issueToken']);
        Route::post('agents/{agent:uuid}/rotate', [AgentController::class, 'rotate']);
        Route::delete('agents/{agent:uuid}/tokens/{token}', [AgentController::class, 'revokeToken']);
        Route::delete('agents/{agent:uuid}/tokens/{token}/record', [AgentController::class, 'destroyToken']);
        Route::delete('agents/{agent:uuid}', [AgentController::class, 'destroy']);
        Route::get('permissions', [AgentController::class, 'matrix']);

        Route::get('approvals', [ApprovalController::class, 'index']);
        Route::get('approvals/{sendRequest:uuid}', [ApprovalController::class, 'show']);
        Route::post('approvals/{sendRequest:uuid}/approve', [ApprovalController::class, 'approve'])->middleware('throttle:mail-ops');
        Route::post('approvals/{sendRequest:uuid}/reject', [ApprovalController::class, 'reject']);
        Route::post('approvals/{sendRequest:uuid}/send', [ApprovalController::class, 'send'])->middleware('throttle:mail-ops');
        Route::post('approvals/{sendRequest:uuid}/rearm', [ApprovalController::class, 'rearm']);

        Route::get('audit-logs', [AuditLogController::class, 'index']);

        Route::get('oauth-requests/{id}', [OAuthConsentController::class, 'show']);
        Route::post('oauth-requests/{id}/approve', [OAuthConsentController::class, 'approve']);
        Route::post('oauth-requests/{id}/deny', [OAuthConsentController::class, 'deny']);

        Route::get('settings', [SettingsController::class, 'show']);
        Route::put('settings', [SettingsController::class, 'update']);
        Route::put('settings/password', [SettingsController::class, 'password']);
        Route::get('settings/sessions', [SettingsController::class, 'sessions']);
        Route::delete('settings/sessions/others', [SettingsController::class, 'revokeOtherSessions']);
        Route::delete('settings/sessions/{id}', [SettingsController::class, 'revokeSession']);
        Route::post('settings/two-factor', [SettingsController::class, 'enableTwoFactor']);
        Route::post('settings/two-factor/confirm', [SettingsController::class, 'confirmTwoFactor']);
        Route::delete('settings/two-factor', [SettingsController::class, 'disableTwoFactor']);
    });
});

// MCP client OAuth sign-in. The consent screen itself is the SPA page /connect/{id}.
Route::get('oauth/authorize', [McpOAuthController::class, 'authorize'])->middleware('throttle:oauth')->name('mcp-oauth.authorize');

Route::middleware('auth')->group(function () {
    Route::get('oauth/{provider}/redirect', [OAuthController::class, 'redirect'])->whereIn('provider', ['gmail', 'microsoft'])->name('oauth.redirect');
    Route::get('oauth/{provider}/callback', [OAuthController::class, 'callback'])->whereIn('provider', ['gmail', 'microsoft'])->name('oauth.callback');
});

// Single-page dashboard shell for every other path.
Route::view('/login', 'app')->name('login');
Route::view('/{any?}', 'app')->where('any', '^(?!api/|mcp$|mcp/|oauth/|up$|register$|\.well-known/oauth-|\.well-known/openid-configuration).*$')->name('dashboard');
