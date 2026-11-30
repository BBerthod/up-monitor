<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Behind Cloudflare, the IP forwarded by Traefik is the Cloudflare edge; the visitor's
 * address only survives in CF-Connecting-IP. Runs after TrustProxies and before any
 * route middleware, so rate limiters and logs see the visitor.
 */
class TrustCloudflareClientIp
{
    public function handle(Request $request, Closure $next): Response
    {
        $visitor = $request->headers->get('CF-Connecting-IP');

        // CF-Connecting-IP is forgeable by anyone reaching the origin directly: honour it
        // only when the address forwarded by our own proxy is a Cloudflare edge.
        if (config('trustedproxy.cloudflare.enabled')
            && $request->isFromTrustedProxy()
            && filter_var($visitor, FILTER_VALIDATE_IP) !== false
            && IpUtils::checkIp($request->ip(), config('trustedproxy.cloudflare.ranges'))) {
            // Request::ip() reads X-Forwarded-For from a trusted peer, and Symfony keys its
            // cache on the header value, so replacing the header is enough to switch the IP.
            $request->headers->set('X-Forwarded-For', $visitor);
        }

        return $next($request);
    }
}
