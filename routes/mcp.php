<?php

use App\Http\Controllers\McpController;
use Illuminate\Support\Facades\Route;

Route::match(['GET', 'POST', 'DELETE', 'OPTIONS'], config('nexus.mcp.path', 'mcp'), McpController::class)->name('mcp');
