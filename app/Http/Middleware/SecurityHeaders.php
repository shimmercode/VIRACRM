<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * REQ-10.05 — baseline security headers.
 *
 * Deliberately conservative, because this application is served from a shared
 * host behind configuration we do not control. Everything here is safe to send
 * from PHP alone and cannot break a host's own header rules.
 *
 * NOTE ON CSP: `script-src 'self'` is used without 'unsafe-inline' for scripts.
 * The interface ships a small external JS file rather than inline handlers
 * precisely so this policy can stay strict.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');

        /*
         * §10 names HTTPS among the baseline security requirements, and HSTS is
         * the only part of HTTPS an application can enforce — the certificate and
         * the redirect are the host's job.
         *
         * SENT ONLY OVER TLS, and that condition is not decoration. Browsers
         * ignore HSTS on a plaintext response, so sending it there achieves
         * nothing; worse, a hardcoded max-age on a host that is later moved to
         * TLS would pin every client's browser to https for a year with no way
         * for the operator to back out — and the owner-acceptance phase runs on
         * a LAN address over plain HTTP. `secure` is true only when the request
         * arrived over TLS (or a trusted proxy asserted it), so a plain-HTTP
         * install is unaffected and cannot be bricked by this header.
         *
         * No `includeSubDomains` and no `preload`: this product is installed on a
         * shared cPanel host where other subdomains exist and are not ours to
         * make promises about. `preload` is effectively irreversible.
         */
        if ($request->isSecure()) {
            $response->headers->set(
                'Strict-Transport-Security',
                'max-age=31536000',
            );
        }

        // The review environment must never be indexed or archived. The layout
        // already carries a robots meta tag; this is the header-level twin, so
        // the rule survives even for pages rendered without that layout.
        if (config('review.enabled')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        }

        // Only the device APIs actually needed; none are.
        $response->headers->set('Permissions-Policy', 'geolocation=(), camera=(), microphone=(), payment=()');

        /*
         * Pages contain customer and credential metadata: never cache them.
         *
         * Set unconditionally. This used to be guarded by
         * `if (! $response->headers->has('Cache-Control'))`, which looked
         * defensive but meant the value never shipped at all: Symfony gives
         * every response a default `Cache-Control: no-cache, private`, so the
         * guard was always false. The result was that pages advertising
         * themselves as uncacheable were still storeable — `no-cache` means
         * "revalidate before reuse", not "do not store". Caught by
         * tools/checks/security-headers.mjs (SH-cache).
         */
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');

        $response->headers->set(
            'Content-Security-Policy',
            "default-src 'self'; "
            . "img-src 'self' data:; "
            . "style-src 'self' 'unsafe-inline'; " // inline styles used by Blade component attributes
            . "script-src 'self'; "
            . "font-src 'self'; "
            . "form-action 'self'; "
            . "frame-ancestors 'none'; "
            . "base-uri 'self'; "
            . "object-src 'none'"
        );

        return $response;
    }
}
