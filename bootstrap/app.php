<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/health',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // TLS ends at the reverse proxy, so the scheme must come from X-Forwarded-Proto
        // or redirects built from the request (url.intended, back) point to http://.
        // X-Forwarded-For gives rate limiters the real client. Both are honoured only from
        // the peers in config('trustedproxy.proxies'), and only with the proxy secret when
        // config('trustedproxy.secret') is set; both are read by TrustProxies at request time
        // (config is not loaded yet here). Host/Port stay ignored so the host is never spoofed.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class, \App\Http\Middleware\TrustProxies::class);

        // Outermost, so that error and maintenance pages carry the policy too.
        $middleware->prepend(\App\Http\Middleware\ContentSecurityPolicy::class);

        // Global, so it runs before the throttle middleware of both web and api groups.
        $middleware->append(\App\Http\Middleware\TrustCloudflareClientIp::class);

        $middleware->api(prepend: [
            \Illuminate\Routing\Middleware\ThrottleRequests::class.':api',
        ]);

        // Log out the other sessions of a user as soon as their password changes.
        $middleware->authenticateSessions();

        $middleware->web(append: [
            \App\Http\Middleware\ResolveSiteScope::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \App\Http\Middleware\NoIndexPrivatePages::class,
        ]);
        $middleware->alias([
            'admin' => \App\Http\Middleware\IsAdmin::class,
            // Declares the token abilities an API route accepts; read by RequireDeclaredTokenAbility.
            'ability' => \Laravel\Sanctum\Http\Middleware\CheckForAnyAbility::class,
        ]);

        // Refuse restricted tokens before route model binding resolves any id.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\RequireDeclaredTokenAbility::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A refused two-factor code may still be valid (rate limit): keep it out of the session store.
        $exceptions->dontFlash(['code']);
    })->create();
