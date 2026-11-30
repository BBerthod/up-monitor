<?php

namespace Tests\Unit\Services\Containers;

use App\Models\Server;
use App\Models\ServerContainer;
use App\Models\Site;
use App\Models\Team;
use App\Services\Containers\ContainerSiteLinker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContainerSiteLinkerTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.dokploy.api_token' => 'test-token', 'services.dokploy.base_url' => 'https://dok.test']);
        $this->team = Team::factory()->create();
        $this->server = Server::factory()->withoutMonitoring()->create(['team_id' => $this->team->id]);
    }

    /**
     * application.one / compose.one as Dokploy answers them: the whole object,
     * environment variables included, with `appName` among the fields. An id the
     * maps do not know answers 404.
     *
     * @param  array<string, string>  $applications  applicationId => appName
     * @param  array<string, string>  $composes  composeId => appName
     */
    private function fakeDokploy(array $applications = ['app-id-1' => 'shop-app-abc123', 'app-id-2' => 'blog-app-def456'], array $composes = ['cmp-id-1' => 'shop-stack-xyz789']): void
    {
        Http::fake([
            '*/api/application.one*' => fn (Request $r) => isset($applications[$r->data()['applicationId'] ?? ''])
                ? Http::response(['applicationId' => $r->data()['applicationId'], 'appName' => $applications[$r->data()['applicationId']], 'env' => 'SECRET_VALUE=do-not-keep'])
                : Http::response(['message' => 'Not found'], 404),
            '*/api/compose.one*' => fn (Request $r) => isset($composes[$r->data()['composeId'] ?? ''])
                ? Http::response(['composeId' => $r->data()['composeId'], 'appName' => $composes[$r->data()['composeId']], 'env' => 'SECRET_VALUE=do-not-keep'])
                : Http::response(['message' => 'Not found'], 404),
        ]);
    }

    private function site(array $attrs = []): Site
    {
        return Site::factory()->create($attrs + ['team_id' => $this->team->id, 'server_id' => $this->server->id]);
    }

    private function swarm(string $name): ServerContainer
    {
        return ServerContainer::factory()->swarm()->create(['server_id' => $this->server->id, 'name' => $name]);
    }

    private function compose(string $project, string $name = 'web'): ServerContainer
    {
        return ServerContainer::factory()->compose($project)->create(['server_id' => $this->server->id, 'name' => $name]);
    }

    private function link(): int
    {
        return app(ContainerSiteLinker::class)->link($this->server);
    }

    public function test_application_site_is_linked_to_the_swarm_service_with_its_app_name(): void
    {
        $this->fakeDokploy();
        $site = $this->site(['dokploy_app_id' => 'app-id-1', 'dokploy_resource_type' => 'application']);
        $match = $this->swarm('shop-app-abc123');
        $other = $this->swarm('blog-app-def456');
        $compose = $this->compose('shop-app-abc123');

        $this->assertSame(1, $this->link());

        $this->assertSame($site->id, $match->fresh()->site_id);
        $this->assertNull($other->fresh()->site_id);
        $this->assertNull($compose->fresh()->site_id, 'An application only matches a swarm service');
        $this->assertFalse($match->fresh()->site_link_manual);
        Http::assertSent(fn (Request $r) => $r->hasHeader('x-api-key', 'test-token') && str_contains($r->url(), '/api/application.one'));
    }

    public function test_compose_site_is_linked_to_the_compose_project(): void
    {
        $this->fakeDokploy();
        $site = $this->site(['dokploy_app_id' => 'cmp-id-1', 'dokploy_resource_type' => 'compose']);
        $web = $this->compose('shop-stack-xyz789', 'web');
        $db = $this->compose('shop-stack-xyz789', 'db');
        $swarm = $this->swarm('shop-stack-xyz789');

        $this->assertSame(2, $this->link());

        $this->assertSame($site->id, $web->fresh()->site_id);
        $this->assertSame($site->id, $db->fresh()->site_id);
        $this->assertNull($swarm->fresh()->site_id);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/api/application.one'));
    }

    public function test_site_without_resource_type_falls_back_to_compose_after_application(): void
    {
        $this->fakeDokploy();
        $app = $this->site(['dokploy_app_id' => 'app-id-1', 'dokploy_resource_type' => null]);
        $stack = $this->site(['dokploy_app_id' => 'cmp-id-1', 'dokploy_resource_type' => null]);
        $swarm = $this->swarm('shop-app-abc123');
        $compose = $this->compose('shop-stack-xyz789');

        $this->assertSame(2, $this->link());

        $this->assertSame($app->id, $swarm->fresh()->site_id);
        $this->assertSame($stack->id, $compose->fresh()->site_id);
        // app: application.one only. stack: application.one (404) then compose.one.
        Http::assertSentCount(3);
    }

    public function test_a_container_is_never_linked_to_a_site_of_another_team(): void
    {
        $this->fakeDokploy();
        $this->site([
            'team_id' => Team::factory()->create()->id,
            'dokploy_app_id' => 'app-id-1', 'dokploy_resource_type' => 'application',
        ]);
        $container = $this->swarm('shop-app-abc123');

        $this->assertSame(0, $this->link());

        $this->assertNull($container->fresh()->site_id);
        Http::assertNothingSent();
    }

    public function test_a_manual_link_is_never_overwritten_or_removed(): void
    {
        $this->fakeDokploy();
        $auto = $this->site(['dokploy_app_id' => 'app-id-1', 'dokploy_resource_type' => 'application']);
        $chosen = $this->site(['dokploy_app_id' => null]);
        $container = $this->swarm('shop-app-abc123');
        $container->update(['site_id' => $chosen->id, 'site_link_manual' => true]);
        $orphan = $this->swarm('unrelated-service');
        $orphan->update(['site_id' => $chosen->id, 'site_link_manual' => true]);

        $this->assertSame(2, $this->link());

        $this->assertSame($chosen->id, $container->fresh()->site_id);
        $this->assertSame($chosen->id, $orphan->fresh()->site_id);
        $this->assertNotSame($auto->id, $container->fresh()->site_id);
    }

    public function test_a_stale_automatic_link_is_removed_once_its_site_is_resolved(): void
    {
        $this->fakeDokploy();
        $site = $this->site(['dokploy_app_id' => 'app-id-1', 'dokploy_resource_type' => 'application']);
        $matching = $this->swarm('shop-app-abc123');
        $stale = $this->swarm('old-service');
        $stale->update(['site_id' => $site->id]);

        $this->link();
        $this->assertSame($site->id, $matching->fresh()->site_id);
        $this->assertNull($stale->fresh()->site_id, 'The container no longer matches the resolved app name');

        // The site loses its Dokploy id: it is no longer a candidate, the link goes away.
        $site->update(['dokploy_app_id' => null]);
        $this->link();
        $this->assertNull($matching->fresh()->site_id);
    }

    public function test_a_failed_lookup_keeps_the_existing_link_and_is_not_cached(): void
    {
        // Three passes: a 500, a dropped connection, then a 200 without `appName`.
        Http::fake(['*/api/application.one*' => Http::sequence()
            ->push('boom', 500)
            ->pushFailedConnection()
            ->push(['name' => 'no app name here'])]);
        $site = $this->site(['dokploy_app_id' => 'app-id-1', 'dokploy_resource_type' => 'application']);
        $linked = $this->swarm('shop-app-abc123');
        $linked->update(['site_id' => $site->id]);

        foreach (range(1, 3) as $pass) {
            $this->assertSame(1, $this->link(), "pass {$pass}");
            $this->assertSame($site->id, $linked->fresh()->site_id, "pass {$pass}");
            $this->assertNull(Cache::get('dokploy:app-name:application:app-id-1'), 'A failure is never cached');
        }
        Http::assertSentCount(3);
    }

    public function test_one_failed_site_does_not_block_the_others(): void
    {
        $this->fakeDokploy(['app-id-2' => 'blog-app-def456']);
        $failing = $this->site(['dokploy_app_id' => 'app-id-1', 'dokploy_resource_type' => 'application']);
        $working = $this->site(['dokploy_app_id' => 'app-id-2', 'dokploy_resource_type' => 'application']);
        $kept = $this->swarm('shop-app-abc123');
        $kept->update(['site_id' => $failing->id]);
        $new = $this->swarm('blog-app-def456');

        $this->link();

        $this->assertSame($failing->id, $kept->fresh()->site_id);
        $this->assertSame($working->id, $new->fresh()->site_id);
    }

    public function test_unconfigured_api_changes_nothing_and_sends_no_request(): void
    {
        Http::fake();
        config(['services.dokploy.api_token' => null]);
        $site = $this->site(['dokploy_app_id' => 'app-id-1', 'dokploy_resource_type' => 'application']);
        $linked = $this->swarm('shop-app-abc123');
        $linked->update(['site_id' => $site->id]);
        $unlinked = $this->swarm('blog-app-def456');

        $this->assertSame(1, $this->link());

        $this->assertSame($site->id, $linked->fresh()->site_id);
        $this->assertNull($unlinked->fresh()->site_id);
        Http::assertNothingSent();
    }

    public function test_a_second_pass_makes_no_new_http_call(): void
    {
        $this->fakeDokploy();
        $this->site(['dokploy_app_id' => 'app-id-1', 'dokploy_resource_type' => 'application']);
        $this->site(['dokploy_app_id' => 'cmp-id-1', 'dokploy_resource_type' => 'compose']);
        $this->swarm('shop-app-abc123');
        $this->compose('shop-stack-xyz789');

        $this->assertSame(2, $this->link());
        Http::assertSentCount(2);

        $this->assertSame(2, $this->link());
        Http::assertSentCount(2);
    }

    public function test_only_the_app_name_is_cached(): void
    {
        $this->fakeDokploy();
        $this->site(['dokploy_app_id' => 'app-id-1', 'dokploy_resource_type' => 'application']);
        $this->site(['dokploy_app_id' => 'cmp-id-1', 'dokploy_resource_type' => 'compose']);

        $this->link();

        $this->assertSame('shop-app-abc123', Cache::get('dokploy:app-name:application:app-id-1'));
        $this->assertSame('shop-stack-xyz789', Cache::get('dokploy:app-name:compose:cmp-id-1'));
        $this->assertStringNotContainsString('do-not-keep', serialize([
            Cache::get('dokploy:app-name:application:app-id-1'),
            Cache::get('dokploy:app-name:compose:cmp-id-1'),
        ]));
    }
}
