<?php

namespace App\Http\Middleware;

use App\Security\AuditLogger;
use App\Services\Agents\AgentAuthenticator;
use App\Services\MCP\AgentContext;
use App\Services\OAuth\McpOAuthServer;
use App\Services\SettingsService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateAgent
{
    public function __construct(
        private readonly AgentAuthenticator $authenticator,
        private readonly AgentContext $context,
        private readonly AuditLogger $audit,
        private readonly SettingsService $settings,
        private readonly McpOAuthServer $oauth,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Answer preflight before the MCP server is built. Building it requires an
        // authenticated agent, so an unauthenticated OPTIONS used to 500.
        if ($request->isMethod('OPTIONS')) {
            return response()->noContent(204, [
                'Allow' => 'POST, DELETE, OPTIONS',
                'Cache-Control' => 'no-store',
                'Access-Control-Allow-Methods' => 'GET, POST, DELETE, OPTIONS',
                'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, Mcp-Session-Id, MCP-Protocol-Version, Mcp-Method, Mcp-Name, Last-Event-ID',
                'Access-Control-Max-Age' => '600',
            ]);
        }

        if (! $this->settings->get('mcp_enabled')) {
            return $this->jsonRpcError(503, -32000, 'The MCP endpoint is disabled by the owner.');
        }

        $failKey = 'mcp-auth-fail:'.$request->ip();
        if (RateLimiter::tooManyAttempts($failKey, 20)) {
            return $this->jsonRpcError(429, -32000, 'Too many failed authentication attempts.')
                ->header('Retry-After', (string) RateLimiter::availableIn($failKey));
        }

        $token = $this->authenticator->authenticate($request->bearerToken());

        if (! $token) {
            RateLimiter::hit($failKey, 300);
            if ($request->bearerToken()) {
                $this->audit->system('security', 'mcp_auth_failed', 'denied', ['ip' => $request->ip()], 'warning');
            }

            $response = $this->jsonRpcError(401, -32001, 'Missing or invalid agent credential.');

            // Only with OAuth enabled: a Bearer challenge makes clients such as mcp-remote
            // drop a static token and start OAuth discovery, which is the point here.
            if ($this->oauth->enabled()) {
                $error = $request->bearerToken() ? ', error="invalid_token"' : '';
                $response->headers->set('WWW-Authenticate', 'Bearer resource_metadata="'.$this->oauth->protectedResourceMetadataUrl().'"'.$error);
            }

            return $response;
        }

        $this->context->set($token);
        $this->authenticator->touch($token, (string) $request->ip(), $request->userAgent());

        return $next($request);
    }

    private function jsonRpcError(int $status, int $code, string $message): Response
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
