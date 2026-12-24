<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\ContainerEventType;
use App\Enums\InsightType;
use App\Models\ContainerEvent;
use App\Models\ContainerMetric;
use App\Models\Insight;
use App\Models\Server;
use App\Models\ServerContainer;
use App\Models\ServerMetric;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ContainerControllerTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Server $server;

    private ServerContainer $container;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->team = Team::factory()->create(['name' => 'Example']);
        $user = User::factory()->create(['team_id' => $this->team->id, 'name' => 'Demo Example', 'email' => 'demo@example.com']);
        $this->server = Server::factory()->withoutMonitoring()->create(['team_id' => $this->team->id, 'name' => 'server-example']);
        $this->container = ServerContainer::factory()->swarm()->create(['server_id' => $this->server->id, 'name' => 'app-example']);
        Cache::put("containers:last:{$this->server->id}", now()->toIso8601String());
        $this->actingAs($user);
    }

    private function showUrl(): string
    {
        return route('servers.containers.show', [$this->server, $this->container]);
    }

    private function alert(string $severity = 'critical', array $attrs = []): Insight
    {
        return Insight::factory()->create($attrs + [
            'team_id' => $this->team->id, 'server_id' => $this->server->id,
            'site' => 'example.com', 'type' => InsightType::CONTAINER_HEALTH,
            'severity' => $severity, 'title' => 'Example alert',
            'payload' => ['container_key' => $this->container->key, 'server_id' => $this->server->id],
        ]);
    }

    public function test_index_lists_containers_of_selected_server(): void
    {
        $other = Server::factory()->withoutMonitoring()->create(['team_id' => $this->team->id, 'name' => 'other-example']);
        ServerContainer::factory()->create(['server_id' => $other->id, 'name' => 'other-example']);
        ServerContainer::factory()->create(['server_id' => $this->server->id, 'name' => 'removed-example', 'removed_at' => now()]);
        $this->alert('warning');
        $this->alert();
        ContainerEvent::factory()->create(['server_container_id' => $this->container->id, 'type' => ContainerEventType::DEPLOY, 'occurred_at' => now()->subHour()]);
        $response = $this->get(route('containers.index', ['server' => $this->server->id]))->assertOk();
        $response->assertInertia(fn ($page) => $page->component('Containers/Index')
            ->has('servers', 2)->where('server', ['id' => $this->server->id, 'name' => 'server-example'])
            ->has('containers', 1)->where('containers.0.status', 'critical')->where('containers.0.alert_title', 'Example alert')
            ->where('containers.0.recently_deployed', true)->where('containers.0.mem_ratio', 0.43)
            ->where('summary.total', 1)->where('summary.critical', 1)->has('events', 1));
        $props = $response->viewData('page')['props'];
        $this->assertEqualsCanonicalizing([
            'id', 'key', 'kind', 'group', 'project', 'name', 'image', 'state', 'health',
            'replicas_running', 'replicas_desired', 'cpu_percent', 'mem_used_mb', 'mem_limit_mb',
            'mem_ratio', 'started_at', 'status', 'alert_title', 'recently_deployed',
            'site', 'site_link_manual',
        ], array_keys($props['containers'][0]));
        $this->assertEqualsCanonicalizing(['total', 'running', 'critical', 'warning', 'healthy', 'with_healthcheck', 'no_limit', 'stopped', 'hidden_tasks', 'captured_at', 'stale'], array_keys($props['summary']));
        $this->assertEqualsCanonicalizing(['mem_total_mb', 'containers_mem_mb', 'nproc', 'load_avg_1', 'disk_used_gb', 'disk_total_gb'], array_keys($props['host']));
        $this->assertEqualsCanonicalizing(['id', 'container_id', 'container_name', 'project', 'type', 'occurred_at', 'exit_code', 'message'], array_keys($props['events'][0]));
    }

    public function test_index_without_servers_renders_empty_state(): void
    {
        $this->server->delete();
        $this->get('/containers')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Containers/Index')->where('server', null)->where('summary', null)
            ->where('host', null)->has('servers', 0)->has('containers', 0)->has('events', 0));
    }

    public function test_server_containers_page_props(): void
    {
        Cache::put("containers:host:{$this->server->id}", ['mem_total_mb' => 4096, 'nproc' => 4]);
        ServerMetric::factory()->create(['server_id' => $this->server->id, 'load_avg_1' => 1.5, 'disk_used_gb' => 20, 'disk_total_gb' => 80]);
        $this->get(route('servers.containers', $this->server))->assertOk()->assertInertia(fn ($page) => $page
            ->component('Servers/Containers')->where('view', 'dock')->has('containers', 1)
            ->where('host.mem_total_mb', 4096)->where('host.nproc', 4)->where('host.load_avg_1', 1.5)
            ->where('host.containers_mem_mb', 222)->where('summary.stale', false));
        $this->get(route('servers.containers', [$this->server, 'view' => 'mosaic']))->assertInertia(fn ($p) => $p->where('view', 'mosaic'));
        $this->get(route('servers.containers', [$this->server, 'view' => 'invalid']))->assertInertia(fn ($p) => $p->where('view', 'dock'));
    }

    public function test_show_returns_history_by_period(): void
    {
        // Fixed buckets: two points share an hour, two hours share a six-hour bin.
        $this->travelTo(now()->setTime(18, 0));
        foreach ([['12:10', 100, 2], ['12:20', 300, 4], ['13:10', 500, 6]] as [$time, $mem, $cpu]) {
            ContainerMetric::factory()->create(['server_container_id' => $this->container->id,
                'captured_at' => now()->setTimeFromTimeString($time), 'mem_used_mb' => $mem, 'cpu_percent' => $cpu, 'mem_limit_mb' => null]);
        }
        ContainerMetric::factory()->create(['server_container_id' => $this->container->id, 'captured_at' => now()->subDays(8), 'mem_used_mb' => 700]);
        ContainerMetric::factory()->create(['server_container_id' => $this->container->id, 'captured_at' => now()->subDays(31)]);
        $this->get($this->showUrl().'?period=24h')->assertOk()->assertInertia(fn ($p) => $p
            ->where('period', '24h')->has('history', 3)->where('history.0.mem', 100)->where('history.0.limit', null));
        $this->get($this->showUrl().'?period=7d')->assertOk()->assertInertia(fn ($p) => $p
            ->where('period', '7d')->has('history', 2)->where('history.0.mem', 200)->where('history.0.cpu', 3)->where('history.0.limit', null));
        $this->get($this->showUrl().'?period=30d')->assertOk()->assertInertia(fn ($p) => $p
            ->where('period', '30d')->has('history', 2)->where('history.1.mem', 300)->where('history.1.cpu', 4));
        $this->get($this->showUrl().'?period=invalid')->assertInertia(fn ($p) => $p->where('period', '7d')->has('history', 2));
    }

    public function test_show_returns_rules_and_events(): void
    {
        $alert = $this->alert();
        $this->alert('warning', ['acknowledged_at' => now()]);
        $this->alert('warning', ['payload' => ['container_key' => 'swarm:other-example']]);
        ContainerEvent::factory()->create(['server_container_id' => $this->container->id, 'occurred_at' => now()->subDays(10)]);
        ContainerEvent::factory()->create(['server_container_id' => $this->container->id, 'occurred_at' => now()->subDays(31)]);
        $this->get($this->showUrl())->assertOk()->assertInertia(fn ($p) => $p->component('Containers/Show')
            ->has('events', 1)->has('rules', 11)->has('rules.0', fn ($r) => $r->hasAll(['rule', 'label', 'when', 'status', 'severity']))
            ->has('insights', 1)->where('insights.0.id', $alert->id)->where('container.restart_count', 0)
            ->where('container.image_size_mb', 256)->where('container.status', 'critical'));
    }

    public function test_other_team_container_returns_404(): void
    {
        $otherTeam = Team::factory()->create(['name' => 'Other Example']);
        $other = Server::factory()->withoutMonitoring()->create(['team_id' => $otherTeam->id, 'name' => 'other-example']);
        $container = ServerContainer::factory()->create(['server_id' => $other->id, 'name' => 'other-example']);
        $this->get(route('servers.containers.show', [$other, $container]))->assertNotFound();
        $this->get(route('servers.containers', $other))->assertNotFound();
        $this->get(route('containers.index', ['server' => $other->id]))->assertNotFound();
    }

    public function test_container_of_another_server_returns_404(): void
    {
        $other = Server::factory()->withoutMonitoring()->create(['team_id' => $this->team->id, 'name' => 'other-example']);
        $this->get(route('servers.containers.show', [$other, $this->container]))->assertNotFound();
    }

    public function test_status_is_stale_when_last_snapshot_is_old(): void
    {
        Cache::put("containers:last:{$this->server->id}", now()->subMinutes(config('monitoring.container_health.stale_minutes') + 1)->toIso8601String());
        $this->alert('warning');
        $this->get(route('servers.containers', $this->server))->assertInertia(fn ($p) => $p
            ->where('containers.0.status', 'stale')->where('summary.stale', true));
        $this->assertDatabaseCount('insights', 1);
        $this->alert();
        $this->get(route('servers.containers', $this->server))->assertInertia(fn ($p) => $p->where('containers.0.status', 'critical'));
        $this->assertDatabaseCount('insights', 2);
    }

    public function test_index_defaults_to_a_server_with_active_containers_and_limits_events(): void
    {
        Server::factory()->withoutMonitoring()->create(['team_id' => $this->team->id, 'name' => 'a-empty-example']);
        ContainerEvent::factory()->count(51)->create([
            'server_container_id' => $this->container->id, 'occurred_at' => now()->subHour(),
        ]);
        ContainerEvent::factory()->create([
            'server_container_id' => $this->container->id, 'occurred_at' => now()->subDays(8),
        ]);
        $latest = ContainerEvent::factory()->create([
            'server_container_id' => $this->container->id, 'occurred_at' => now(),
        ]);
        $this->get(route('containers.index'))->assertInertia(fn ($p) => $p
            ->where('server.id', $this->server->id)->has('events', 50)->where('events.0.id', $latest->id));
    }

    public function test_status_and_deployment_are_scoped_to_each_container_and_server(): void
    {
        $this->container->update(['state' => 'exited']);
        $this->get(route('servers.containers', $this->server))->assertInertia(fn ($p) => $p
            ->where('containers.0.status', 'stopped')->where('containers.0.recently_deployed', false));
        $other = Server::factory()->withoutMonitoring()->create(['team_id' => $this->team->id, 'name' => 'other-example']);
        $this->alert('critical', ['server_id' => $other->id]);
        $this->alert('critical', ['acknowledged_at' => now()]);
        ContainerEvent::factory()->create(['server_container_id' => $this->container->id,
            'type' => ContainerEventType::DEPLOY, 'occurred_at' => now()->subHours(3)]);
        $this->get(route('servers.containers', $this->server))->assertInertia(fn ($p) => $p
            ->where('containers.0.status', 'stopped')->where('containers.0.recently_deployed', false));
        $this->alert('warning', ['title' => 'Example warning']);
        $this->get(route('servers.containers', $this->server))->assertInertia(fn ($p) => $p
            ->where('containers.0.status', 'warning')->where('containers.0.alert_title', 'Example warning'));
        $this->alert('critical', ['title' => 'Example critical']);
        $this->get(route('servers.containers', $this->server))->assertInertia(fn ($p) => $p
            ->where('containers.0.status', 'critical')->where('containers.0.alert_title', 'Example critical'));
    }

    public function test_inventory_queries_do_not_grow_per_container(): void
    {
        $this->alert();
        $queryCount = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->get(route('servers.containers', $this->server))->assertOk();
            $count = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "insights"') || str_contains($q['query'], 'from "container_events"')
            )->count();
            DB::disableQueryLog();

            return $count;
        };
        $single = $queryCount();
        for ($i = 0; $i < 10; $i++) {
            $container = ServerContainer::factory()->create(['server_id' => $this->server->id, 'name' => 'app-example-'.$i]);
            $this->alert('warning', ['payload' => ['container_key' => $container->key]]);
            ContainerEvent::factory()->create(['server_container_id' => $container->id,
                'type' => ContainerEventType::DEPLOY, 'occurred_at' => now()->subHour()]);
        }
        $this->assertLessThanOrEqual($single, $queryCount());
    }

    public function test_demo_seeder_uses_first_existing_team_and_serves_fresh_inventory(): void
    {
        Team::factory()->create(['name' => 'Other Example']);
        $this->seed(\Database\Seeders\ContainerDemoSeeder::class);
        $server = Server::withoutGlobalScopes()->where('name', 'containers-example')->firstOrFail();
        $this->assertSame($this->team->id, $server->team_id);
        $this->get(route('servers.containers', $server))->assertInertia(fn ($p) => $p
            ->has('containers', 40)->where('summary.no_limit', 3)->where('summary.stopped', 1)
            ->where('summary.critical', 1)->where('summary.stale', false)->where('host.nproc', 8));
        $container = $server->containers()->where('name', 'app-example-8')->firstOrFail();
        $this->get(route('servers.containers.show', [$server, $container]))->assertInertia(fn ($p) => $p
            ->has('history', 169)->has('events', 7));
    }

    public function test_demo_seeder_creates_a_team_and_demo_user_when_none_exist(): void
    {
        auth()->logout();
        User::query()->delete();
        Team::query()->delete();
        $this->seed(\Database\Seeders\ContainerDemoSeeder::class);
        $user = User::where('email', 'demo@example.com')->firstOrFail();
        $this->assertNotNull($user->team_id);
        $this->actingAs($user)->get(route('containers.index'))->assertInertia(fn ($p) => $p
            ->has('servers', 1)->has('containers', 40)->where('summary.stale', false));
    }

    public function test_no_limit_container_has_null_ratio(): void
    {
        $this->container->update(['mem_limit_mb' => null]);
        $this->get(route('servers.containers', $this->server))->assertInertia(fn ($p) => $p
            ->where('containers.0.mem_ratio', null)->where('containers.0.mem_limit_mb', null)->where('summary.no_limit', 1));
        $this->get($this->showUrl())->assertInertia(fn ($p) => $p->where('container.mem_ratio', null));
    }
}
