<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\RequireDeclaredTokenAbility;
use App\Models\Monitor;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Tests\TestCase;

/**
 * A personal access token without `*` reaches only the API routes that declare
 * one of its abilities; full tokens and session requests are unaffected.
 */
class RestrictedTokenAccessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every API route a restricted token may reach, with the abilities it accepts.
     * Changing this list is a deliberate widening or narrowing of token access.
     */
    private const DECLARED = [
        'GET api/sites/{site}/milestones' => ['seo:read'],
        'GET api/recommendations' => ['seo:read'],
        'GET api/sites/{site}/recommendations' => ['seo:read'],
        'POST api/sites/{site}/recommendations/batch' => ['seo:write'],
        'PATCH api/recommendations/{recommendation}' => ['seo:write'],
        'POST api/sites/{site}/recommendations' => ['seo:write'],
        'POST api/insights/{insight}/snooze' => ['insights:write'],
        'POST api/insights/{insight}/unsnooze' => ['insights:write'],
        'GET api/search-engine-updates' => ['seo:read'],
        'GET api/sites' => ['seo:read'],
        'GET api/sites/{site}' => ['seo:read'],
        'GET api/sites/{site}/bing/page-stats' => ['seo:read'],
        'GET api/sites/{site}/ai-referrals' => ['seo:read'],
        'GET api/sites/{site}/backlinks' => ['seo:read'],
        'GET api/sites/{site}/index-states' => ['seo:read'],
        'GET api/sites/{site}/labs/competitors' => ['seo:read'],
        'GET api/sites/{site}/labs/ranked-keywords' => ['seo:read'],
        'GET api/dataforseo/spend' => ['seo:read'],
        'POST api/serp/overlap' => ['seo:write'],
        'POST api/keywords/research' => ['seo:write'],
        'GET api/keywords/research' => ['seo:read'],
        'GET api/keywords/research/{research}' => ['seo:read'],
        'GET api/sites/{site}/page-revenue' => ['seo:read'],
        'GET api/sites/{site}/seo-brief' => ['seo:read'],
        'PUT api/sites/{site}/seo-brief' => ['seo:write'],
        'GET api/sites/{site}/seo-daily' => ['seo:read'],
        'GET api/sites/{site}/seo-insights' => ['seo:read'],
        'GET api/sites/{site}/serp/ai-overviews' => ['seo:read'],
        'GET api/sites/{site}/serp/competitors' => ['seo:read'],
        'GET api/sites/{site}/serp/health' => ['seo:read'],
        'GET api/sites/{site}/tracked-keywords' => ['seo:read'],
        'POST api/sites/{site}/tracked-keywords/import' => ['keywords:write'],
        'PATCH api/sites/{site}/tracked-keywords/{trackedKeyword}' => ['keywords:write'],
        'GET api/sites/{site}/url-crux' => ['seo:read'],
        'GET api/sites/{site}/zombie-pages' => ['seo:read'],
        'GET api/tracked-keywords/{trackedKeyword}/history' => ['seo:read'],
        'GET api/tracked-keywords/{trackedKeyword}/serp/latest' => ['seo:read'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    /** Authenticate the next requests with a real personal access token. */
    private function withAbilities(User $user, array $abilities): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('test', $abilities)->plainTextToken);
    }

    /** @return array{0: User, 1: Site, 2: Monitor} */
    private function teamWithData(): array
    {
        $team = Team::factory()->create();

        return [
            User::factory()->create(['team_id' => $team->id]),
            Site::factory()->for($team)->create(),
            Monitor::factory()->for($team)->create(),
        ];
    }

    public function test_a_seo_read_token_reads_seo_data_and_its_team_sites(): void
    {
        [$user, $site] = $this->teamWithData();
        $this->withAbilities($user, ['seo:read']);

        $this->getJson('/api/sites')->assertOk()->assertJsonPath('data.0.id', $site->id);
        $this->getJson("/api/sites/{$site->id}")->assertOk()->assertJsonPath('data.id', $site->id);
        $this->getJson("/api/sites/{$site->id}/seo-daily")->assertOk();
        $this->getJson("/api/sites/{$site->id}/tracked-keywords")->assertOk();
        $this->getJson("/api/sites/{$site->id}/seo-brief")->assertOk();
    }

    public function test_a_seo_read_token_is_refused_on_writes_and_undeclared_reads(): void
    {
        [$user, $site, $monitor] = $this->teamWithData();
        $this->withAbilities($user, ['seo:read']);

        $this->getJson('/api/monitors')->assertForbidden();
        $this->postJson('/api/monitors', $this->monitorPayload())->assertForbidden();
        $this->deleteJson("/api/monitors/{$monitor->id}")->assertForbidden();
        $this->putJson("/api/sites/{$site->id}", ['alias' => 'renamed'])->assertForbidden();
        $this->deleteJson("/api/sites/{$site->id}")->assertForbidden();
        $this->putJson("/api/sites/{$site->id}/seo-brief", ['audience' => 'Hikers'])->assertForbidden();

        $this->assertModelExists($monitor);
        $this->assertModelExists($site);
        $this->assertSame(1, Monitor::count());
        $this->assertNotSame('renamed', $site->fresh()->alias);
        $this->assertNull($site->seoBrief()->first());
    }

    public function test_a_full_token_keeps_its_access(): void
    {
        [$user, $site, $monitor] = $this->teamWithData();
        $this->withAbilities($user, ['*']);

        $this->getJson('/api/sites')->assertOk();
        $this->getJson("/api/sites/{$site->id}/seo-daily")->assertOk();
        $this->getJson('/api/monitors')->assertOk();
        $this->postJson('/api/monitors', $this->monitorPayload())->assertCreated();
        $this->putJson("/api/sites/{$site->id}/seo-brief", ['audience' => 'Hikers'])->assertOk();
        $this->deleteJson("/api/monitors/{$monitor->id}")->assertNoContent();
    }

    public function test_session_requests_are_not_restricted(): void
    {
        [$user, $site] = $this->teamWithData();

        $this->actingAs($user)->getJson('/api/monitors')->assertOk();
        $this->getJson("/api/sites/{$site->id}")->assertOk();
    }

    public function test_a_seo_read_token_cannot_reach_another_teams_site(): void
    {
        [$user, $site] = $this->teamWithData();
        [, $foreign] = $this->teamWithData();
        $this->withAbilities($user, ['seo:read']);

        $this->getJson('/api/sites')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $site->id);
        $this->getJson("/api/sites/{$foreign->id}")->assertNotFound();
        $this->getJson("/api/sites/{$foreign->id}/seo-daily")->assertNotFound();
        $this->getJson("/api/sites/{$foreign->id}/seo-brief")->assertNotFound();
    }

    public function test_declared_routes_match_the_reviewed_list(): void
    {
        $declared = [];
        foreach ($this->authenticatedApiRoutes() as [$method, $route]) {
            if ($abilities = $this->declaredAbilities($route)) {
                $declared["{$method} {$route->uri()}"] = $abilities;
            }
        }
        ksort($declared);
        $expected = self::DECLARED;
        ksort($expected);

        $this->assertSame($expected, $declared);
    }

    public function test_every_authenticated_api_route_refuses_restricted_tokens_without_a_declared_ability(): void
    {
        // A refused request must be refused by the ability check, not by the rate limiter.
        $this->withoutMiddleware(ThrottleRequests::class);
        [$user] = $this->teamWithData();
        $noAbility = $user->createToken('none', [])->plainTextToken;
        $everyDeclared = $user->createToken('all-declared', ['seo:read', 'seo:write', 'keywords:write'])->plainTextToken;

        $routes = $this->authenticatedApiRoutes();
        $this->assertGreaterThan(count(self::DECLARED), count($routes));

        foreach ($routes as [$method, $route]) {
            $this->assertContains(
                RequireDeclaredTokenAbility::class,
                $route->gatherMiddleware(),
                "{$method} {$route->uri()} is authenticated without the token ability guard.",
            );

            $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            $tokens = ['no ability' => $noAbility];
            if ($this->declaredAbilities($route) === []) {
                $tokens['every declared ability'] = $everyDeclared;
            }

            foreach ($tokens as $label => $token) {
                $this->app['auth']->forgetGuards();
                $this->withToken($token)->json($method, $uri)->assertStatus(403, "{$method} {$uri} with {$label}");
            }
        }
    }

    /**
     * Method and route of every API route behind `auth:sanctum`.
     *
     * @return list<array{0: string, 1: Route}>
     */
    private function authenticatedApiRoutes(): array
    {
        $routes = [];
        foreach (app(Router::class)->getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/') || ! in_array('auth:sanctum', $route->gatherMiddleware(), true)) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes[] = [$method, $route];
            }
        }

        return $routes;
    }

    /** @return list<string> */
    private function declaredAbilities(Route $route): array
    {
        $prefix = CheckForAnyAbility::class.':';

        return collect(app(Router::class)->gatherRouteMiddleware($route))
            ->filter(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, $prefix))
            ->flatMap(fn (string $middleware) => explode(',', Str::after($middleware, $prefix)))
            ->values()
            ->all();
    }

    private function monitorPayload(): array
    {
        return [
            'name' => 'Token monitor',
            'url' => 'https://example.com',
            'type' => 'http',
            'method' => 'GET',
            'expected_status_code' => 200,
            'interval' => 5,
        ];
    }
}
