<?php

use App\Http\Controllers\McpOAuthController;
use App\Http\Controllers\UnsupportedOAuthController;
use Illuminate\Support\Facades\Route;

/*
| OAuth for MCP clients. These routes stay outside the web group (no session,
| cookies or CSRF) so POST is not turned into a CSRF or HTML page by the
| dashboard shell. Until the owner enables OAuth in Settings, every one of them
| answers with UnsupportedOAuthController's JSON 404 and no metadata.
*/
$reject = UnsupportedOAuthController::class;
$methods = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

Route::match($methods, '.well-known/oauth-protected-resource/{rest?}', [McpOAuthController::class, 'protectedResource'])->where('rest', '.*');
Route::match($methods, '.well-known/oauth-authorization-server/{rest?}', [McpOAuthController::class, 'authorizationServer'])->where('rest', '.*');
Route::match($methods, 'oauth/register', [McpOAuthController::class, 'register'])->middleware('throttle:oauth-register');
Route::match($methods, 'oauth/token', [McpOAuthController::class, 'token'])->middleware('throttle:oauth');

Route::match($methods, '.well-known/openid-configuration/{rest?}', $reject)->where('rest', '.*');
Route::match($methods, 'register', $reject);
Route::match($methods, 'mcp/{rest}', $reject)->where('rest', '.+');
