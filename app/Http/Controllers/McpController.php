<?php

namespace App\Http\Controllers;

use App\Services\MCP\ErrorOnlyLogger;
use App\Services\MCP\McpServerFactory;
use Illuminate\Http\Request;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

/**
 * Remote MCP endpoint (Streamable HTTP) served by the official PHP MCP SDK.
 * Each POST is handled within a normal PHP-FPM request; the standalone GET
 * SSE stream is not offered (the SDK answers 405), which the spec permits.
 */
class McpController extends Controller
{
    public function __invoke(Request $request, McpServerFactory $factory): Response
    {
        $psr17 = new Psr17Factory;
        $psrRequest = (new PsrHttpFactory($psr17, $psr17, $psr17, $psr17))->createRequest($request);

        $allowedHosts = array_values(array_unique(array_merge(
            config('nexus.mcp.allowed_hosts'),
            array_filter([parse_url((string) config('app.url'), PHP_URL_HOST)]),
        )));

        $transport = new StreamableHttpTransport(
            $psrRequest,
            $psr17,
            $psr17,
            new ErrorOnlyLogger,
            [new CorsMiddleware, new DnsRebindingProtectionMiddleware($allowedHosts, $psr17, $psr17)],
            (int) config('nexus.mcp.max_body_bytes'),
        );

        $psrResponse = $factory->build()->run($transport);

        $streamed = str_starts_with($psrResponse->getHeaderLine('Content-Type'), 'text/event-stream');
        $response = (new HttpFoundationFactory)->createResponse($psrResponse, $streamed);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
