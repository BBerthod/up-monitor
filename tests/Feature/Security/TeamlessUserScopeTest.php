<?php

namespace Tests\Feature\Security;

use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Server;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The three team scopes (TeamScope, ScopedByTeam, ScopedByMonitorTeam) used to
 * skip filtering when the authenticated user had no team, so a teamless user
 * read the rows of every team. Such a user must now see nothing, while a
 * context without any authenticated user (jobs, commands, scheduler) still
 * reads every row and a user with a team still reads only that team's rows.
 */
class TeamlessUserScopeTest extends TestCase
{
    use RefreshDatabase;

    private Team $teamA;

    private Team $teamB;

    /** @var array<string, array<string, int>> model => [team key => id] */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->teamA = Team::factory()->create();
        $this->teamB = Team::factory()->create();

        foreach (['a' => $this->teamA, 'b' => $this->teamB] as $key => $team) {
            $monitor = Monitor::factory()->for($team)->create([
                'name' => "example-monitor-{$key}",
                'url' => "https://{$key}.example.com",
            ]);
            $site = Site::factory()->for($team)->create([
                'alias' => "example-site-{$key}",
                'primary_domain' => "{$key}.example.com",
                'domains' => ["{$key}.example.com"],
            ]);
            $server = Server::factory()->for($team)->create(['name' => "example-server-{$key}"]);
            $incident = MonitorIncident::factory()->create(['monitor_id' => $monitor->id]);

            $this->ids[Monitor::class][$key] = $monitor->id;
            $this->ids[Site::class][$key] = $site->id;
            $this->ids[Server::class][$key] = $server->id;
            $this->ids[MonitorIncident::class][$key] = $incident->id;
        }
    }

    /** @return array<string, array{class-string}> */
    public static function scopedModels(): array
    {
        return [
            'TeamScope (Monitor)' => [Monitor::class],
            'ScopedByTeam (Site)' => [Site::class],
            'ScopedByTeam (Server)' => [Server::class],
            'ScopedByMonitorTeam (MonitorIncident)' => [MonitorIncident::class],
        ];
    }

    /** @param  class-string<\Illuminate\Database\Eloquent\Model>  $model */
    #[DataProvider('scopedModels')]
    public function test_a_user_without_a_team_sees_no_row(string $model): void
    {
        $this->actingAs(User::factory()->create(['team_id' => null]));

        $this->assertSame(2, $model::withoutGlobalScopes()->count());
        $this->assertSame(0, $model::query()->count());
    }

    /** @param  class-string<\Illuminate\Database\Eloquent\Model>  $model */
    #[DataProvider('scopedModels')]
    public function test_without_an_authenticated_user_every_row_is_visible(string $model): void
    {
        $this->assertGuest();

        $this->assertEqualsCanonicalizing(
            array_values($this->ids[$model]),
            $model::query()->pluck('id')->all(),
        );
    }

    /** @param  class-string<\Illuminate\Database\Eloquent\Model>  $model */
    #[DataProvider('scopedModels')]
    public function test_a_user_with_a_team_sees_only_its_own_rows(string $model): void
    {
        $this->actingAs(User::factory()->create(['team_id' => $this->teamA->id]));

        $this->assertSame([$this->ids[$model]['a']], $model::query()->pluck('id')->all());
    }

    public function test_a_user_without_a_team_gets_empty_list_pages(): void
    {
        $this->actingAs(User::factory()->create(['team_id' => null]));

        $this->get(route('monitors.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Monitors/Index')->has('monitors', 0));

        $this->get(route('incidents.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Incidents/Index')
                ->has('incidents.data', 0)
                ->has('monitors', 0)
                ->where('activeCount', 0)
            );
    }

    public function test_a_user_without_a_team_finds_nothing_through_search(): void
    {
        $this->actingAs(User::factory()->create(['team_id' => null]));

        $this->getJson(route('search', ['q' => 'example']))
            ->assertOk()
            ->assertExactJson([
                'monitors' => [],
                'incidents' => [],
                'notification_channels' => [],
                'status_pages' => [],
                'sites' => [],
                'servers' => [],
            ]);
    }

    public function test_a_user_with_a_team_finds_only_its_own_rows_through_search(): void
    {
        $this->actingAs(User::factory()->create(['team_id' => $this->teamA->id]));

        $response = $this->getJson(route('search', ['q' => 'example']))->assertOk();

        $this->assertSame([$this->ids[Monitor::class]['a']], array_column($response->json('monitors'), 'id'));
        $this->assertSame([$this->ids[MonitorIncident::class]['a']], array_column($response->json('incidents'), 'id'));
        $this->assertSame([$this->ids[Site::class]['a']], array_column($response->json('sites'), 'id'));
        $this->assertSame([$this->ids[Server::class]['a']], array_column($response->json('servers'), 'id'));
    }
}
