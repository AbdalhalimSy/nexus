<?php

namespace App\Http\Controllers;

use App\Services\OAuth\McpOAuthServer;
use App\Services\OAuth\OAuthError;
use App\Services\OAuth\RedirectableOAuthError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Public OAuth endpoints for MCP clients. Everything here answers as if OAuth did
 * not exist (UnsupportedOAuthController) until the owner turns it on in Settings.
 * No cookies are read or set: these endpoints sit outside the "web" group.
 */
class McpOAuthController extends Controller
{
    private const CORS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, Authorization, MCP-Protocol-Version',
        'Access-Control-Max-Age' => '600',
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(private readonly McpOAuthServer $server) {}

    public function protectedResource(Request $request): BaseResponse
    {
        return $this->guarded($request, fn () => $this->metadata($request, $this->server->protectedResourceMetadata()));
    }

    public function authorizationServer(Request $request): BaseResponse
    {
        return $this->guarded($request, fn () => $this->metadata($request, $this->server->authorizationServerMetadata()));
    }

    private function metadata(Request $request, array $document): BaseResponse
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return $this->error(new OAuthError('invalid_request', 'Use GET.', 405));
        }

        return response()->json($document, 200, self::CORS);
    }

    public function register(Request $request): BaseResponse
    {
        return $this->guarded($request, function () use ($request) {
            if (! $request->isMethod('POST')) {
                return $this->error(new OAuthError('invalid_request', 'Use POST with a JSON client metadata document.', 405));
            }
            try {
                $client = $this->server->register($request->json()->all(), $request->ip());
            } catch (OAuthError $e) {
                return $this->error($e);
            }

            return response()->json($this->server->registrationResponse($client), 201, self::CORS);
        });
    }

    public function token(Request $request): BaseResponse
    {
        return $this->guarded($request, function () use ($request) {
            if (! $request->isMethod('POST')) {
                return $this->error(new OAuthError('invalid_request', 'Use POST.', 405));
            }
            try {
                return response()->json($this->server->token($request->all()), 200, self::CORS + ['Pragma' => 'no-cache']);
            } catch (OAuthError $e) {
                return $this->error($e);
            }
        });
    }

    /** Browser entry point. Validates the request, parks it and opens the consent screen. */
    public function authorize(Request $request): RedirectResponse|Response|JsonResponse
    {
        if (! $this->server->enabled()) {
            return app(UnsupportedOAuthController::class)();
        }

        try {
            $validated = $this->server->validateAuthorizationRequest($request->query());
        } catch (RedirectableOAuthError $e) {
            return redirect()->away($this->server->errorRedirect($e));
        } catch (OAuthError $e) {
            // Never redirect to an unverified URI: explain on our own page.
            return response($this->errorPage($e->getMessage()), 400, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
        }

        return redirect('/connect/'.$this->server->park($validated));
    }

    private function guarded(Request $request, callable $handler): BaseResponse
    {
        if (! $this->server->enabled()) {
            return app(UnsupportedOAuthController::class)();
        }
        if ($request->isMethod('OPTIONS')) {
            return response()->noContent(204, self::CORS);
        }

        return $handler();
    }

    private function error(OAuthError $e): JsonResponse
    {
        $headers = self::CORS;
        if ($e->status === 401) {
            $headers['WWW-Authenticate'] = 'Basic realm="oauth"';
        }

        return response()->json($e->toArray(), $e->status, $headers);
    }

    private function errorPage(string $message): string
    {
        $safe = e($message);

        return "<!doctype html><meta charset=\"utf-8\"><title>Sign-in request rejected</title><body style=\"font:15px/1.5 system-ui,sans-serif;max-width:32rem;margin:15vh auto;padding:0 1rem;color:#1f1d1a\"><h1 style=\"font-size:1.25rem\">This sign-in request can't be completed</h1><p>{$safe}</p><p style=\"color:#6b6560\">Return to your AI client and connect again.</p></body>";
    }
}
