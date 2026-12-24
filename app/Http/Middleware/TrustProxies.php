<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\TrustProxies as BaseTrustProxies;
use Illuminate\Http\Request;

/**
 * Any container on the proxy's Docker network is a private peer and could forge
 * X-Forwarded-For or CF-Connecting-IP. When a shared secret is configured, the
 * forwarded headers are honoured only if the reverse proxy also sent that secret.
 */
class TrustProxies extends BaseTrustProxies
{
    public const SECRET_HEADER = 'X-Proxy-Secret';

    public function handle(Request $request, Closure $next)
    {
        $authentic = $this->carriesProxySecret($request);

        // Never let the secret reach logs, error reports or responses.
        $request->headers->remove(self::SECRET_HEADER);
        $request->server->remove('HTTP_X_PROXY_SECRET');

        if (! $authentic) {
            // Trusted proxies are static: reset them so a previous request's trust never leaks.
            $request::setTrustedProxies([], $this->getTrustedHeaderNames());

            return $next($request);
        }

        return parent::handle($request, $next);
    }

    private function carriesProxySecret(Request $request): bool
    {
        $secret = config('trustedproxy.secret');

        if ($secret === null || $secret === '') {
            return true;
        }

        // A duplicated header comes as several values: refuse rather than pick one.
        $sent = $request->headers->all(self::SECRET_HEADER);

        return is_string($secret)
            && count($sent) === 1
            && is_string($sent[0])
            && $sent[0] !== ''
            && hash_equals($secret, $sent[0]);
    }
}
