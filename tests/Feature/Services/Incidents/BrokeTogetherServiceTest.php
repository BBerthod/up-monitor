<?php

namespace Tests\Feature\Services\Incidents;

use App\Enums\ContainerEventType;
use App\Enums\IncidentCause;
use App\Models\ContainerEvent;
use App\Models\DeployEvent;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Server;
use App\Models\ServerContainer;
use App\Models\ServerMetric;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Services\Incidents\BrokeTogetherService;
use App\Support\SiteScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BrokeTogetherServiceTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-01-10 03:00:00');
        $this->team = Team::factory()->create();
        $this->server = Server::factory()->for($this->team)->create(['name' => 'atlas']);
    }

    // ── What is linked ──────────────────────────────────────────────────────

    public function test_nothing_is_shown_when_nothing_is_down(): void
    {
        $site = $this->site('shop');
        MonitorIncident::factory()->resolved()->for($this->monitor($site))->create();
        MonitorIncident::factory()->for($this->monitor($site))->create(['cause' => IncidentCause::FUNCTIONAL]);
        $this->monitor($site, ['is_active' => false])->incidents()->create(['started_at' => now()->subHour(), 'cause' => IncidentCause::TIMEOUT]);

        $this->assertNull($this->board());
    }

    public function test_an_event_on_the_container_of_the_same_site_is_quoted_with_its_delay(): void
    {
        $site = $this->site('shop');
        $this->event($this->container('shop-db', $site), ContainerEventType::OOM, 71);
        $this->event($this->container('shop-web', $site), ContainerEventType::DEPLOY, 100);
        $this->outage($site, 48);

        $board = $this->board();

        $this->assertSame(['shop went down 23 minutes after its container shop-db was killed for lack of memory.'], $board['facts']);
        $this->assertTrue($board['linked']);
        $this->assertNull($board['note']);
    }

    public function test_the_restart_that_follows_a_failure_does_not_replace_it(): void
    {
        $site = $this->site('shop');
        $db = $this->container('shop-db', $site);
        $this->event($db, ContainerEventType::OOM, 71);
        $this->event($db, ContainerEventType::RESTART, 70);
        $this->outage($site, 48);

        $this->assertStringContainsString('23 minutes after its container shop-db was killed', $this->board()['facts'][0]);
    }

    public function test_a_container_without_a_link_follows_its_application_when_it_serves_one_site(): void
    {
        $site = $this->site('shop');
        $this->container('shop-web', $site, 'shop-stack');
        $this->event($this->container('shop-db', null, 'shop-stack'), ContainerEventType::CRASH, 40);
        $this->outage($site, 30);

        $this->assertSame(['shop went down 10 minutes after its container shop-db crashed.'], $this->board()['facts']);
    }

    public function test_a_deploy_of_the_same_application_is_quoted(): void
    {
        $site = $this->site('shop', ['dokploy_app_id' => 'app-1']);
        $this->deploy('app-1', 'shop-production', 34);
        $this->outage($site, 30);

        $board = $this->board();

        $this->assertSame(['shop went down 4 minutes after a deploy of shop-production.'], $board['facts']);
        $this->assertTrue($this->lane($board, 'deploys')['rows'][0]['linked']);
    }

    public function test_most_sites_of_a_server_falling_together_is_said_with_what_the_server_did(): void
    {
        $sites = collect(range(1, 4))->map(fn (int $i): Site => $this->site("site-{$i}"));
        foreach ([30, 28, 27] as $i => $minutes) {
            $this->outage($sites[$i], $minutes);
        }
        $this->disk([70 => 80, 45 => 95, 40 => 95, 20 => 96, 1 => 96]);

        $board = $this->board();

        $this->assertSame(
            ['3 of the 4 sites on atlas had a monitor go down within 3 minutes, the first one 15 minutes after disk use on atlas was first measured above 92%.'],
            $board['facts'],
        );
        $this->assertTrue($this->lane($board, 'servers')['rows'][0]['linked']);
    }

    public function test_a_server_that_stopped_reporting_is_quoted_for_its_only_site(): void
    {
        $this->disk([40 => 50, 35 => 50]);
        $this->outage($this->site('shop'), 32);

        $this->assertSame(['shop went down 3 minutes after the last report from atlas.'], $this->board()['facts']);
    }

    public function test_an_outage_without_a_link_is_not_covered_by_the_sentence_of_another(): void
    {
        $shop = $this->site('shop');
        $this->event($this->container('shop-db', $shop), ContainerEventType::OOM, 50);
        $this->outage($shop, 48);
        $this->outage($this->site('blog', ['server_id' => null]), 47);

        $board = $this->board();

        $this->assertCount(1, $board['facts']);
        $this->assertSame('No related event on record before blog went down.', $board['note']);
    }

    // ── What must never be linked ───────────────────────────────────────────

    public function test_two_close_events_without_a_known_relation_stay_apart(): void
    {
        $this->event($this->container('blog-db', $this->site('blog')), ContainerEventType::OOM, 49);
        $this->event($this->container('mail', null), ContainerEventType::CRASH, 49);
        $this->deploy('app-of-another-site', 'blog', 49);
        $this->outage($this->site('shop'), 48);

        $board = $this->board();

        $this->assertNothingLinked($board);
        // Still drawn, and marked as unrelated.
        $this->assertSame([[], [false, false]], [$this->lane($board, 'containers')['rows'], array_column($this->lane($board, 'containers')['loose'], 'linked')]);
        $this->assertSame([[], [false]], [$this->lane($board, 'deploys')['rows'], array_column($this->lane($board, 'deploys')['loose'], 'linked')]);
    }

    public function test_a_server_shared_by_forty_sites_does_not_explain_one_of_them(): void
    {
        $sites = collect(range(1, 40))->map(fn (int $i): Site => $this->site("site-{$i}"));
        $this->disk([70 => 80, 50 => 95, 20 => 95, 1 => 95]);
        $this->outage($sites[0], 48);
        $this->outage($sites[1], 47);

        $board = $this->board();

        $this->assertNothingLinked($board);
        $row = $this->lane($board, 'servers')['rows'][0];
        $this->assertFalse($row['linked']);
        $this->assertSame('disk use above 92%, outage on 2 of its 40 sites', $row['detail']);
    }

    public function test_an_application_shared_by_several_sites_links_none_of_them(): void
    {
        $shop = $this->site('shop');
        $this->container('shop-web', $shop, 'shared');
        $this->event($this->container('blog-web', $this->site('blog'), 'shared'), ContainerEventType::CRASH, 49);
        $this->event($this->container('shared-db', null, 'shared'), ContainerEventType::OOM, 49);
        $this->outage($shop, 48);

        $this->assertNothingLinked($this->board());
    }

    public function test_the_same_application_name_on_another_server_is_another_application(): void
    {
        $shop = $this->site('shop');
        $this->container('web', $shop, 'stack');
        $other = Server::factory()->for($this->team)->create();
        $this->event(ServerContainer::factory()->for($other)->compose('stack')->create(['name' => 'db']), ContainerEventType::OOM, 49);
        $this->outage($shop, 48);

        $this->assertNothingLinked($this->board());
    }

    public function test_an_event_after_the_outage_or_long_before_it_is_not_quoted(): void
    {
        $shop = $this->site('shop');
        $db = $this->container('shop-db', $shop);
        $this->event($db, ContainerEventType::OOM, 47);
        $this->event($db, ContainerEventType::CRASH, 110);
        $this->outage($shop, 48);

        $this->assertNothingLinked($this->board());
    }

    public function test_sites_of_one_server_falling_hours_apart_did_not_fall_together(): void
    {
        $this->outage($this->site('shop'), 200);
        $this->outage($this->site('blog'), 20);

        $this->assertNothingLinked($this->board());
    }

    public function test_a_threshold_crossed_before_the_first_known_sample_has_no_quotable_date(): void
    {
        $this->outage($this->site('shop'), 340);
        $this->disk(array_fill_keys(range(400, 1, -5), 95));

        $board = $this->board();

        $this->assertNothingLinked($board);
        $this->assertNull($this->lane($board, 'servers')['rows'][0]['spans'][0]['from']);
    }

    public function test_a_compose_application_deployed_at_once_is_one_deploy(): void
    {
        $shop = $this->site('shop');
        foreach (['web', 'worker', 'db'] as $name) {
            $this->event($this->container($name, $shop, 'shop-stack'), ContainerEventType::DEPLOY, 200);
        }
        $this->outage($shop, 48);

        $rows = $this->lane($this->board(), 'deploys')['rows'];

        $this->assertSame(['shop-stack'], array_column($rows, 'label'));
        $this->assertCount(1, $rows[0]['marks']);
    }

    public function test_the_same_container_name_on_two_servers_names_the_server(): void
    {
        $shop = $this->site('shop');
        $this->outage($shop, 26);
        $edge = Server::factory()->for($this->team)->create(['name' => 'edge']);
        $this->event($this->container('shop-worker', $shop), ContainerEventType::DEPLOY, 200);
        $this->event(ServerContainer::factory()->for($edge)->swarm()->create(['name' => 'shop-worker', 'site_id' => $shop->id]), ContainerEventType::DEPLOY, 200);
        $this->event($this->container('shop-web', $shop), ContainerEventType::DEPLOY, 210);

        $this->assertEqualsCanonicalizing(
            ['shop-worker (atlas)', 'shop-worker (edge)', 'shop-web'],
            array_column($this->lane($this->board(), 'deploys')['rows'], 'label'),
        );
    }

    public function test_another_team_never_appears(): void
    {
        $other = Team::factory()->create();
        $server = Server::factory()->for($other)->create();
        $site = Site::factory()->for($other)->create(['server_id' => $server->id, 'dokploy_app_id' => 'app-1']);
        $this->event(ServerContainer::factory()->for($server)->create(['site_id' => $site->id]), ContainerEventType::OOM, 49);
        DeployEvent::create(['team_id' => $other->id, 'application_id' => 'app-1', 'application_name' => 'x', 'deployed_at' => now()->subMinutes(49)]);
        MonitorIncident::factory()->for(Monitor::factory()->for($other)->create(['site_id' => $site->id]))->create();
        $this->outage($this->site('shop', ['dokploy_app_id' => 'app-1']), 48);

        $board = $this->board();

        $this->assertNothingLinked($board);
        $this->assertSame([1, 0, 0, 0], array_map(fn (array $lane): int => count($lane['rows']) + count($lane['loose']), $board['lanes']));
    }

    public function test_no_sentence_ever_names_a_cause(): void
    {
        foreach (ContainerEventType::cases() as $i => $type) {
            $site = $this->site("site-{$i}", ['server_id' => null]);
            $this->event($this->container("c-{$i}", $site), $type, 50);
            $this->outage($site, 48);
        }

        $board = $this->board();

        $this->assertCount(3, $board['facts']);
        foreach ([...$board['facts'], $board['note']] as $sentence) {
            $this->assertDoesNotMatchRegularExpression('/because|caused|due to|root|reason|explain/i', $sentence);
        }
    }

    // ── Axis, scope, cost ───────────────────────────────────────────────────

    public function test_the_axis_widens_for_an_older_outage_and_says_when_it_starts_before(): void
    {
        $this->outage($this->site('shop'), 8 * 60);
        $this->assertSame(12, $this->board()['hours']);

        MonitorIncident::query()->update(['started_at' => now()->subDays(3)]);
        $board = $this->board();

        $this->assertSame(24, $board['hours']);
        $this->assertSame(['None of these outages started in the last 24 hours.'], $board['facts']);
        $this->assertNull($this->lane($board, 'sites')['rows'][0]['spans'][0]['from']);
    }

    public function test_focused_on_a_site_only_what_is_linked_to_it_is_shown(): void
    {
        $shop = $this->site('shop');
        $blog = $this->site('blog', ['server_id' => null]);
        $this->event($this->container('shop-db', $shop), ContainerEventType::OOM, 50);
        $this->event($this->container('blog-db', $blog), ContainerEventType::OOM, 50);
        $this->outage($shop, 48);
        $this->outage($blog, 47);

        $board = $this->board(SiteScope::forSite($blog));

        $this->assertSame(['blog went down 3 minutes after its container blog-db was killed for lack of memory.'], $board['facts']);
        $this->assertSame(['blog-db'], array_column($this->lane($board, 'containers')['rows'], 'label'));
        $this->assertNull($this->board(SiteScope::forSite($this->site('calm'))));
    }

    public function test_the_number_of_queries_does_not_depend_on_the_number_of_outages(): void
    {
        $seed = function (int $i): void {
            $site = $this->site("site-{$i}", ['dokploy_app_id' => "app-{$i}"]);
            $this->event($this->container("db-{$i}", $site), ContainerEventType::OOM, 50);
            $this->deploy("app-{$i}", "app-{$i}", 60);
            $this->outage($site, 48);
        };
        $count = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->board();

            return count(DB::getQueryLog());
        };

        $seed(1);
        $this->disk([60 => 95, 1 => 95]);
        $one = $count();
        foreach (range(2, 30) as $i) {
            $seed($i);
        }

        $this->assertSame($one, $count());
        $board = $this->board();
        $this->assertCount(4, $this->lane($board, 'sites')['rows']);
        $this->assertSame(26, $this->lane($board, 'sites')['more']);
    }

    public function test_the_incidents_page_carries_the_board(): void
    {
        $user = User::factory()->create(['team_id' => $this->team->id]);
        $this->actingAs($user)->get(route('incidents.index'))->assertInertia(fn (Assert $page) => $page->where('together', null));

        $this->outage($this->site('shop'), 48);

        $this->get(route('incidents.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('together.hours', 6)
            ->has('together.lanes', 4)
            ->where('together.facts.0', 'No related event on record in the hour before shop went down.'));
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $board */
    private function assertNothingLinked(array $board): void
    {
        $this->assertFalse($board['linked']);
        $this->assertCount(1, $board['facts']);
        $this->assertStringStartsWith('No related event on record', $board['facts'][0]);
    }

    private function board(?SiteScope $scope = null): ?array
    {
        return app(BrokeTogetherService::class)->board($this->team, $scope);
    }

    private function lane(array $board, string $key): array
    {
        return collect($board['lanes'])->firstWhere('key', $key);
    }

    private function site(string $alias, array $attributes = []): Site
    {
        $site = Site::factory()->for($this->team)->create(['alias' => $alias, 'server_id' => $this->server->id, 'dokploy_app_id' => null, ...$attributes]);
        $this->monitor($site);

        return $site;
    }

    private function monitor(Site $site, array $attributes = []): Monitor
    {
        return Monitor::factory()->for($this->team)->create(['name' => $site->alias, 'site_id' => $site->id, 'is_active' => true, ...$attributes]);
    }

    private function outage(Site $site, int $minutesAgo): MonitorIncident
    {
        return MonitorIncident::factory()->for(Monitor::where('site_id', $site->id)->firstOrFail())->create(['started_at' => now()->subMinutes($minutesAgo)]);
    }

    private function container(string $name, ?Site $site, ?string $project = null): ServerContainer
    {
        $factory = ServerContainer::factory()->for($this->server);

        return ($project === null ? $factory->swarm() : $factory->compose($project))->create(['name' => $name, 'site_id' => $site?->id]);
    }

    private function event(ServerContainer $container, ContainerEventType $type, int $minutesAgo): void
    {
        ContainerEvent::factory()->for($container)->create(['type' => $type, 'occurred_at' => now()->subMinutes($minutesAgo)]);
    }

    private function deploy(string $applicationId, string $name, int $minutesAgo): void
    {
        DeployEvent::create(['team_id' => $this->team->id, 'application_id' => $applicationId, 'application_name' => $name, 'deployed_at' => now()->subMinutes($minutesAgo)]);
    }

    /** @param array<int, int> $samples minutes ago => disk percent */
    private function disk(array $samples): void
    {
        foreach ($samples as $minutesAgo => $percent) {
            ServerMetric::factory()->for($this->server)->create(['disk_percent' => $percent, 'captured_at' => now()->subMinutes($minutesAgo)]);
        }
    }
}
