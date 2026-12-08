<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline browser-hardening headers for every API response.
 *
 * Only ever ADDS a header that the response (or the web server in front of it) has not already set, so it cannot
 * change a header another layer chose on purpose (Cache-Control, Content-Type, Content-Disposition ...).
 *
 *  - X-Content-Type-Options: nosniff    a browser must not guess a different type for an uploaded / streamed file
 *  - X-Frame-Options: DENY              the API is never meant to be shown inside a frame (clickjacking)
 *  - Referrer-Policy: no-referrer       signed storage links and ids in URLs are not leaked through Referer
 *  - Content-Security-Policy            JSON / XML responses only: nothing may load or run from them
 *  - Strict-Transport-Security          only on an HTTPS request; no includeSubDomains, so sibling hosts are unaffected
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $defaults = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
        ];

        $type = strtolower((string) $response->headers->get('Content-Type', ''));
        if (str_contains($type, 'json') || str_contains($type, 'xml')) {
            $defaults['Content-Security-Policy'] = "default-src 'none'; frame-ancestors 'none'";
        }

        if ($request->isSecure()) {
            $defaults['Strict-Transport-Security'] = 'max-age=31536000';
        }

        foreach ($defaults as $name => $value) {
            if (!$response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
