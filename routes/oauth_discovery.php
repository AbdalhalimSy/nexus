<?php

use App\Http\Controllers\UnsupportedOAuthController;
use Illuminate\Support\Facades\Route;

/*
| OAuth discovery and dynamic client registration are not implemented.
| These routes stay outside the web group so POST is not turned into a
| CSRF or "method not allowed" HTML page by the dashboard shell.
*/
$reject = UnsupportedOAuthController::class;
$methods = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

Route::match($methods, '.well-known/oauth-protected-resource/{rest?}', $reject)->where('rest', '.*');
Route::match($methods, '.well-known/oauth-authorization-server/{rest?}', $reject)->where('rest', '.*');
Route::match($methods, '.well-known/openid-configuration/{rest?}', $reject)->where('rest', '.*');
Route::match($methods, 'register', $reject);
Route::match($methods, 'mcp/{rest}', $reject)->where('rest', '.+');
