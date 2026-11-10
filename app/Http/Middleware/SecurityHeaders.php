<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        /** @var Response $response */
        $response = $next($request);

        $headers = $response->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        $isHtml = str_contains((string) $headers->get('Content-Type'), 'text/html');
        if ($isHtml) {
            $dev = app()->isLocal() && is_file(public_path('hot'));
            $viteDev = $dev ? ' '.trim((string) file_get_contents(public_path('hot'))) : '';
            $viteWs = $dev ? ' '.str_replace(['http://', 'https://'], ['ws://', 'wss://'], trim((string) file_get_contents(public_path('hot')))) : '';

            $headers->set('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                "script-src 'self' 'nonce-{$nonce}'".$viteDev,
                "style-src 'self' 'unsafe-inline'".$viteDev,
                // https: is needed only for remote images the owner explicitly opts into; EmailHtmlSanitizer strips them otherwise.
                "img-src 'self' data: blob: https:",
                "font-src 'self' data:",
                "connect-src 'self'".$viteDev.$viteWs,
                // Sanitized email HTML is rendered in a sandboxed srcdoc iframe.
                "frame-src 'self' about:",
                "object-src 'none'",
                "base-uri 'none'",
                "form-action 'self' https://accounts.google.com https://login.microsoftonline.com",
                "frame-ancestors 'none'",
            ]));
        }

        if ($request->is('api/*')) {
            $headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
