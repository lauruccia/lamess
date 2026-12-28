<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\CspReportController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Intestazioni di sicurezza su ogni risposta. CSP solo sulle pagine del sito e dell'area riservata (mai su /admin: Filament/Livewire
 * usano script inline): poche regole attive e senza rischi, il resto in sola segnalazione ({@see CspReportController}), che non blocca nulla.
 */
final class SecurityHeaders
{
    private const ENFORCED = "base-uri 'self'; object-src 'none'; frame-ancestors 'self'";

    private const REPORT_ONLY = "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data:; "
        ."connect-src 'self'; form-action 'self' https://checkout.stripe.com https://kmoney.it https://*.kmoney.it; report-uri /csp-segnalazioni";

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(self)');
        if (str_contains((string) $response->headers->get('Content-Type', ''), 'text/html') && ! $request->is('admin', 'admin/*')) {
            $response->headers->set('Content-Security-Policy', self::ENFORCED);
            $response->headers->set('Content-Security-Policy-Report-Only', self::REPORT_ONLY);
        }
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=15552000; includeSubDomains');
        }

        return $response;
    }
}
