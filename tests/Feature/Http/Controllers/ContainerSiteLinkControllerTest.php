<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Server;
use App\Models\ServerContainer;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ContainerSiteLinkControllerTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $user;

    private Server $server;

    private ServerContainer $container;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->team = Team::factory()->create();
        $this->user = User::factory()->create(['team_id' => $this->team->id]);
        $this->server = Server::factory()->withoutMonitoring()->create(['team_id' => $this->team->id]);
        $this->container = ServerContainer::factory()->swarm()->create(['server_id' => $this->server->id, 'name' => 'app-example']);
        Cache::put("containers:last:{$this->server->id}", now()->toIso8601String());
    }

    private function url(): string
    {
        return route('servers.containers.site', [$this->server, $this->container]);
    }

    private function site(array $attrs = []): Site
    {
        return Site::factory()->create($attrs + ['team_id' => $this->team->id, 'server_id' => $this->server->id]);
    }

    public function test_a_site_can_be_linked_manually_then_removed(): void
    {
        $site = $this->site();
        $this->actingAs($this->user);

        $this->patch($this->url(), ['site_id' => $site->id])->assertRedirect();
        $this->assertSame($site->id, $this->container->fresh()->site_id);
        $this->assertTrue($this->container->fresh()->site_link_manual);

        $this->patch($this->url(), ['site_id' => null])->assertRedirect();
        $this->assertNull($this->container->fresh()->site_id);
        $this->assertFalse($this->container->fresh()->site_link_manual);
    }

    public function test_a_site_of_another_team_is_refused(): void
    {
        $foreign = Site::factory()->create(['team_id' => Team::factory()->create()->id]);
        $this->actingAs($this->user);

        $this->patch($this->url(), ['site_id' => $foreign->id])->assertSessionHasErrors('site_id');
        $this->patch($this->url(), ['site_id' => 'abc'])->assertSessionHasErrors('site_id');

        $this->assertNull($this->container->fresh()->site_id);
        $this->assertFalse($this->container->fresh()->site_link_manual);
    }

    public function test_a_user_of_another_team_is_refused(): void
    {
        $site = $this->site();
        $outsider = User::factory()->create(['team_id' => Team::factory()->create()->id]);
        $this->actingAs($outsider);

        $status = $this->patch($this->url(), ['site_id' => $site->id])->getStatusCode();

        $this->assertContains($status, [403, 404]);
        $this->assertNull($this->container->fresh()->site_id);
    }

    public function test_a_container_of_another_server_is_not_found(): void
    {
        $other = Server::factory()->withoutMonitoring()->create(['team_id' => $this->team->id]);
        $this->actingAs($this->user);

        $this->patch(route('servers.containers.site', [$other, $this->container]), ['site_id' => null])->assertNotFound();
    }

    public function test_show_page_exposes_the_linked_site_and_the_server_sites(): void
    {
        $linked = $this->site(['alias' => 'shop-example', 'primary_domain' => 'shop.example.com']);
        $this->site(['alias' => 'blog-example']);
        Site::factory()->create(['team_id' => $this->team->id, 'alias' => 'elsewhere-example']);
        $this->container->update(['site_id' => $linked->id, 'site_link_manual' => true]);
        $this->actingAs($this->user);

        $this->get(route('servers.containers.show', [$this->server, $this->container]))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Containers/Show')
                ->where('container.site', ['id' => $linked->id, 'name' => 'shop-example', 'domain' => 'shop.example.com'])
                ->where('container.site_link_manual', true)
                ->has('sites', 2)->where('sites.0.name', 'blog-example'));
    }

    public function test_show_page_keeps_a_linked_site_from_another_server_selectable(): void
    {
        $otherServer = Server::factory()->withoutMonitoring()->create(['team_id' => $this->team->id]);
        $moved = $this->site(['alias' => 'moved-example', 'server_id' => $otherServer->id]);
        $this->container->update(['site_id' => $moved->id, 'site_link_manual' => true]);
        $this->actingAs($this->user);

        $this->get(route('servers.containers.show', [$this->server, $this->container]))->assertOk()
            ->assertInertia(fn ($page) => $page->has('sites', 1)->where('sites.0.id', $moved->id)->where('sites.0.name', 'moved-example'));
    }

    public function test_show_page_never_lists_a_site_of_another_team(): void
    {
        $this->site(['alias' => 'mine-example']);
        Site::factory()->create(['team_id' => Team::factory()->create()->id, 'server_id' => $this->server->id, 'alias' => 'foreign-example']);
        $this->actingAs($this->user);

        $this->get(route('servers.containers.show', [$this->server, $this->container]))->assertOk()
            ->assertInertia(fn ($page) => $page->has('sites', 1)->where('sites.0.name', 'mine-example'));
    }

    public function test_inventory_rows_carry_the_site_without_extra_queries_per_row(): void
    {
        $linked = $this->site();
        $this->container->update(['site_id' => $linked->id]);
        $this->actingAs($this->user);

        $siteQueries = function (int $expectedRows) use ($linked): array {
            $queries = [];
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('servers.containers', $this->server))->assertOk()
                ->assertInertia(fn ($page) => $page->has('containers', $expectedRows)->where('containers.0.site.id', $linked->id));
            foreach (DB::getQueryLog() as $q) {
                // The eager load is the only query by site id; the topbar nav list is cached and unrelated.
                if (str_contains($q['query'], 'from "sites" where "sites"."id" in')) {
                    $queries[] = $q['query'];
                }
            }

            return $queries;
        };

        $single = $siteQueries(1);
        ServerContainer::factory()->swarm()->count(3)->create(['server_id' => $this->server->id, 'site_id' => $linked->id]);
        $many = $siteQueries(4);

        $this->assertSame($single, $many, 'The site relation must be eager-loaded, not queried per row: '.json_encode($many));
    }

    public function test_site_page_lists_its_containers(): void
    {
        $site = $this->site();
        $this->container->update(['site_id' => $site->id]);
        $unlinked = $this->site();
        $this->actingAs($this->user);

        $this->get(route('sites.show', $site))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Sites/Show')
                ->has('containers', 1)
                ->where('containers.0.name', 'app-example')
                ->where('containers.0.server_id', $this->server->id)
                ->where('containers.0.site.id', $site->id));

        $this->get(route('sites.show', $unlinked))->assertOk()
            ->assertInertia(fn ($page) => $page->has('containers', 0));
    }

    private function openAlert(ServerContainer $container, ?int $siteId = null): Insight
    {
        return Insight::factory()->create([
            'team_id' => $this->team->id, 'server_id' => $container->server_id, 'site_id' => $siteId,
            'site' => 'example.com', 'type' => InsightType::CONTAINER_HEALTH,
            'severity' => 'critical', 'title' => 'Example alert',
            'payload' => ['container_key' => $container->key, 'server_id' => $container->server_id],
        ]);
    }

    public function test_site_page_shows_an_alert_raised_before_the_container_was_linked(): void
    {
        $site = $this->site();
        $this->container->update(['site_id' => $site->id]);
        $this->openAlert($this->container, null);
        $this->actingAs($this->user);

        $this->get(route('sites.show', $site))->assertOk()
            ->assertInertia(fn ($page) => $page->has('containers', 1)
                ->where('containers.0.status', 'critical')->where('containers.0.alert_title', 'Example alert'));
    }

    public function test_site_page_ignores_the_alert_of_another_container_on_the_same_server(): void
    {
        $site = $this->site();
        $this->container->update(['site_id' => $site->id]);
        $sibling = ServerContainer::factory()->swarm()->create(['server_id' => $this->server->id, 'name' => 'sibling-example']);
        $this->openAlert($sibling, null);
        $this->actingAs($this->user);

        $this->get(route('sites.show', $site))->assertOk()
            ->assertInertia(fn ($page) => $page->has('containers', 1)->where('containers.0.status', 'ok'));
    }
}
