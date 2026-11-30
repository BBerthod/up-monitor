<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deny by default for restricted personal access tokens.
 *
 * A token without `*` may only call a route that declares, with the `ability`
 * middleware, at least one ability the token holds. A route that declares
 * nothing is refused to such a token. Full tokens and session (SPA) requests
 * pass through unchanged.
 *
 * Runs before route model binding (see bootstrap/app.php), so a refused token
 * learns nothing about which ids exist.
 */
class RequireDeclaredTokenAbility
{
    public function __construct(private readonly Router $router) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if (! $token instanceof PersonalAccessToken || $token->can('*')) {
            return $next($request);
        }

        foreach ($this->declaredAbilities($request) as $ability) {
            if ($token->can($ability)) {
                return $next($request);
            }
        }

        abort(403, 'This token does not grant access to this endpoint.');
    }

    /**
     * Abilities accepted by the `ability:a,b` middleware of the current route.
     *
     * @return list<string>
     */
    private function declaredAbilities(Request $request): array
    {
        $prefix = CheckForAnyAbility::class.':';

        return collect($this->router->gatherRouteMiddleware($request->route()))
            ->filter(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, $prefix))
            ->flatMap(fn (string $middleware) => explode(',', Str::after($middleware, $prefix)))
            ->values()
            ->all();
    }
}
