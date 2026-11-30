<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\MonitorReport;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonitorReportChangesTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->team = Team::factory()->create();
        $this->actingAs(User::factory()->create(['team_id' => $this->team->id, 'role' => 'member']));
    }

    /**
     * @param  list<array<string, mixed>>  $todo
     * @param  list<string>  $sites
     * @param  array<string, mixed>  $overrides
     */
    private function makeRun(array $todo, array $sites = ['alpha', 'bravo'], array $overrides = [], ?Team $team = null): MonitorReport
    {
        return MonitorReport::factory()->create(array_merge([
            'team_id' => ($team ?? $this->team)->id,
            'scope' => 'organization',
            'site_aliases' => $sites,
            'payload' => [
                'todo' => $todo,
                'sites' => array_map(fn (string $alias): array => ['alias' => $alias, 'status' => 'ok'], $sites),
            ],
        ], $overrides));
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $site, string $code, string $title, string $severity = 'HIGH'): array
    {
        return ['site' => $site, 'severity' => $severity, 'code' => $code, 'title' => $title, 'status' => 'open'];
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(string $site, string $code, string $title, string $severity = 'HIGH'): array
    {
        return ['site' => $site, 'severity' => $severity, 'code' => $code, 'title' => $title];
    }

    public function test_new_resolved_and_unchanged(): void
    {
        $previous = $this->makeRun([
            $this->item('alpha', 'ssl', 'Certificate expires soon'),
            $this->item('alpha', 'ttfb', 'Slow TTFB'),
            $this->item('bravo', 'dns', 'Missing record'),
        ], overrides: ['run_at' => now()->subDay()]);
        $current = $this->makeRun([
            $this->item('alpha', 'ssl', 'Certificate expires soon'),
            $this->item('bravo', 'dns', 'Missing record'),
            $this->item('bravo', 'cls', 'Layout shift', 'CRIT'),
        ], overrides: ['run_at' => now()]);

        $this->get(route('monitor-reports.show', $current))
            ->assertInertia(fn (Assert $page) => $page
                ->component('MonitorReports/Show')
                ->where('changes', [
                    'previous' => ['id' => $previous->id, 'run_at' => $previous->run_at->toIso8601String()],
                    'new' => [$this->entry('bravo', 'cls', 'Layout shift', 'CRIT')],
                    'resolved' => [$this->entry('alpha', 'ttfb', 'Slow TTFB')],
                    'unchanged_count' => 2,
                ]));
    }

    public function test_no_previous_run_gives_null(): void
    {
        $only = $this->makeRun([$this->item('alpha', 'ssl', 'Expires')]);

        $this->get(route('monitor-reports.show', $only))
            ->assertInertia(fn (Assert $page) => $page->where('changes', null));
        $this->get(route('monitor-reports.index'))
            ->assertInertia(fn (Assert $page) => $page->where('changes', null));
    }

    public function test_empty_index_has_null_changes(): void
    {
        $this->get(route('monitor-reports.index'))
            ->assertInertia(fn (Assert $page) => $page->where('latest', null)->where('changes', null));
    }

    public function test_previous_run_of_another_scope_is_ignored(): void
    {
        $this->makeRun([$this->item('alpha', 'ssl', 'Expires')], overrides: ['scope' => 'site', 'run_at' => now()->subDay()]);
        $current = $this->makeRun([$this->item('alpha', 'ssl', 'Expires')], overrides: ['run_at' => now()]);

        $this->get(route('monitor-reports.show', $current))
            ->assertInertia(fn (Assert $page) => $page->where('changes', null));
    }

    public function test_previous_run_of_another_team_is_ignored(): void
    {
        $this->makeRun([$this->item('alpha', 'ssl', 'Expires')], overrides: ['run_at' => now()->subDay()], team: Team::factory()->create());
        $current = $this->makeRun([$this->item('alpha', 'ssl', 'Expires')], overrides: ['run_at' => now()]);

        $this->get(route('monitor-reports.show', $current))
            ->assertInertia(fn (Assert $page) => $page->where('changes', null));
    }

    public function test_duplicates_count_once_and_keep_the_most_severe(): void
    {
        $this->makeRun([], overrides: ['run_at' => now()->subDay()]);
        $current = $this->makeRun([
            $this->item('alpha', 'ssl', 'Expires', 'HIGH'),
            $this->item('alpha', 'ssl', '  expires ', 'CRIT'),
            $this->item('alpha', 'ssl', 'Expires', 'HIGH'),
        ], overrides: ['run_at' => now()]);

        $this->get(route('monitor-reports.show', $current))
            ->assertInertia(fn (Assert $page) => $page
                ->where('changes.new', [$this->entry('alpha', 'ssl', '  expires ', 'CRIT')])
                ->where('changes.unchanged_count', 0));
    }

    public function test_site_missing_from_one_run_is_left_out(): void
    {
        $this->makeRun([
            $this->item('alpha', 'ssl', 'Expires'),
            $this->item('bravo', 'dns', 'Missing record'),
        ], sites: ['alpha', 'bravo'], overrides: ['run_at' => now()->subDay()]);
        $current = $this->makeRun([
            $this->item('alpha', 'ssl', 'Expires'),
            $this->item('charlie', 'dns', 'Brand new site issue'),
        ], sites: ['alpha', 'charlie'], overrides: ['run_at' => now()]);

        $this->get(route('monitor-reports.show', $current))
            ->assertInertia(fn (Assert $page) => $page
                ->where('changes.new', [])
                ->where('changes.resolved', [])
                ->where('changes.unchanged_count', 1));
    }

    public function test_entries_without_code_or_site_are_compared_on_what_remains(): void
    {
        $this->makeRun([
            ['site' => 'alpha', 'severity' => 'HIGH', 'title' => 'No code'],
            ['severity' => 'HIGH', 'code' => 'x', 'title' => 'No site'],
            ['site' => 'alpha', 'severity' => 'HIGH', 'title' => 'Gone'],
        ], overrides: ['run_at' => now()->subDay()]);
        $current = $this->makeRun([
            ['site' => 'alpha', 'severity' => 'HIGH', 'code' => null, 'title' => 'no  code'],
            ['site' => null, 'severity' => 'HIGH', 'code' => 'x', 'title' => 'No site'],
            ['site' => 'alpha', 'severity' => 'HIGH', 'title' => 'Fresh'],
        ], overrides: ['run_at' => now()]);

        $this->get(route('monitor-reports.show', $current))
            ->assertInertia(fn (Assert $page) => $page
                ->where('changes.new', [['site' => 'alpha', 'severity' => 'HIGH', 'code' => null, 'title' => 'Fresh']])
                ->where('changes.resolved', [['site' => 'alpha', 'severity' => 'HIGH', 'code' => null, 'title' => 'Gone']])
                ->where('changes.unchanged_count', 2));
    }

    public function test_a_severity_change_is_neither_new_nor_resolved(): void
    {
        $this->makeRun([$this->item('alpha', 'ssl', 'Expires', 'HIGH')], overrides: ['run_at' => now()->subDay()]);
        $current = $this->makeRun([$this->item('alpha', 'ssl', 'Expires', 'CRIT')], overrides: ['run_at' => now()]);

        $this->get(route('monitor-reports.show', $current))
            ->assertInertia(fn (Assert $page) => $page
                ->where('changes.new', [])
                ->where('changes.resolved', [])
                ->where('changes.unchanged_count', 1));
    }

    public function test_new_and_resolved_are_sorted_by_severity_site_then_title(): void
    {
        $previous = [
            $this->item('bravo', 'a', 'Zeta', 'HIGH'),
            $this->item('alpha', 'a', 'Beta', 'HIGH'),
            $this->item('alpha', 'a', 'Alpha', 'HIGH'),
            $this->item('zulu', 'a', 'Last', 'CRIT'),
        ];
        $this->makeRun($previous, ['alpha', 'bravo', 'zulu'], ['run_at' => now()->subDay()]);
        $current = $this->makeRun([], ['alpha', 'bravo', 'zulu'], ['run_at' => now()]);

        $this->get(route('monitor-reports.show', $current))
            ->assertInertia(fn (Assert $page) => $page
                ->where('changes.resolved', [
                    $this->entry('zulu', 'a', 'Last', 'CRIT'),
                    $this->entry('alpha', 'a', 'Alpha'),
                    $this->entry('alpha', 'a', 'Beta'),
                    $this->entry('bravo', 'a', 'Zeta'),
                ]));
    }

    public function test_index_exposes_changes_of_the_latest_full_run_only(): void
    {
        $previous = $this->makeRun([$this->item('alpha', 'ssl', 'Expires')], overrides: ['run_at' => now()->subDays(2)]);
        $this->makeRun([$this->item('alpha', 'cls', 'Shift')], overrides: ['run_at' => now()->subDays(3)]);
        $this->makeRun([$this->item('alpha', 'dns', 'Partial')], overrides: ['scope' => 'site', 'run_at' => now()]);
        $latest = $this->makeRun([$this->item('alpha', 'ttfb', 'Slow')], overrides: ['run_at' => now()->subDay()]);

        $this->get(route('monitor-reports.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('latest.id', $latest->id)
                ->missing('latest.payload')
                ->where('changes.previous.id', $previous->id)
                ->where('changes.new', [$this->entry('alpha', 'ttfb', 'Slow')])
                ->where('changes.resolved', [$this->entry('alpha', 'ssl', 'Expires')])
                ->where('changes.unchanged_count', 0));
    }

    public function test_api_detail_exposes_changes_and_list_does_not(): void
    {
        $previous = $this->makeRun([$this->item('alpha', 'ssl', 'Expires')], overrides: ['run_at' => now()->subDay()]);
        $current = $this->makeRun([$this->item('alpha', 'ttfb', 'Slow')], overrides: ['run_at' => now()]);

        Sanctum::actingAs(User::factory()->create(['team_id' => $this->team->id, 'role' => 'member']), ['*']);

        $this->getJson(route('api.monitor-reports.show', $current))
            ->assertOk()
            ->assertJsonPath('data.changes.previous.id', $previous->id)
            ->assertJsonPath('data.changes.new', [$this->entry('alpha', 'ttfb', 'Slow')])
            ->assertJsonPath('data.changes.resolved', [$this->entry('alpha', 'ssl', 'Expires')])
            ->assertJsonPath('data.changes.unchanged_count', 0);

        $this->getJson(route('api.monitor-reports.show', $previous))
            ->assertOk()
            ->assertJsonPath('data.changes', null);

        $this->getJson(route('api.monitor-reports.index'))
            ->assertOk()
            ->assertJsonMissingPath('data.0.changes');
    }
}
