<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * Bearer-only MCP auth. These paths exist so OAuth discovery and dynamic
 * client registration receive JSON instead of the dashboard HTML shell.
 * The body deliberately contains no OAuth metadata.
 */
class UnsupportedOAuthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'error' => 'not_supported',
            'error_description' => 'SAYA Nexus authenticates MCP clients with a static bearer token and does not support OAuth.',
        ], 404, [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
