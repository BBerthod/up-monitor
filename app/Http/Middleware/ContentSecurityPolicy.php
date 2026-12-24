<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends the content security policy with every HTML page, error pages included.
 *
 * Observed only unless config('csp.enforce') is on: browsers then report what the policy
 * would block to CspReportController without blocking it.
 *
 * The nonce is new on each request. Vite puts it on the tags of @vite; the Blade views give
 * it to @routes and to their inline scripts with Vite::cspNonce().
 */
class ContentSecurityPolicy
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        // The error pages rendered outside a route have no type yet: Symfony makes them HTML when sending.
        $isHtml = str_starts_with($response->headers->get('Content-Type') ?? 'text/html', 'text/html');

        // The Vite dev server is another origin with its own inline scripts: every page would report it.
        if ($isHtml && ! Vite::isRunningHot()) {
            $response->headers->set(
                config('csp.enforce') ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only',
                $this->policy($nonce),
            );
        }

        return $response;
    }

    private function policy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            // Vue components, the Inertia progress bar and the error pages set inline styles.
            "style-src 'self' 'unsafe-inline'",
            // data: is for the icons embedded in the design system stylesheets.
            "img-src 'self' data:",
            "font-src 'self'",
            trim("connect-src 'self' ".$this->realtimeSource()),
            "worker-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            // report-uri alone: every browser honours it, and one that also reads report-to would
            // ignore it for delayed batches in another format.
            'report-uri '.route('api.csp-report', absolute: false),
        ]);
    }

    private function realtimeSource(): string
    {
        ['host' => $host, 'port' => $port, 'scheme' => $scheme] = config('csp.realtime');

        if (blank($host)) {
            return '';
        }

        [$protocol, $defaultPort] = $scheme === 'https' ? ['wss', 443] : ['ws', 80];

        return "{$protocol}://{$host}".(blank($port) || (int) $port === $defaultPort ? '' : ":{$port}");
    }
}
