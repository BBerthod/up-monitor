<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\MonitorReport;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MonitorReportPageTest extends TestCase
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
     * @param  array<string, string|null>  $siteStatuses  alias => status
     * @param  array<string, mixed>  $overrides
     */
    private function report(array $siteStatuses = [], array $overrides = [], ?Team $team = null): MonitorReport
    {
        $sites = [];
        foreach ($siteStatuses as $alias => $status) {
            $sites[] = [
                'alias' => $alias,
                'status' => $status,
                'counts' => ['crit' => 1, 'high' => 0, 'warn' => 2, 'info' => 0],
                'metrics' => ['ttfb' => 123],
            ];
        }

        return MonitorReport::factory()->create(array_merge([
            'team_id' => ($team ?? $this->team)->id,
            'scope' => 'organization',
            'site_aliases' => array_keys($siteStatuses),
            'payload' => ['todo' => [], 'sites' => $sites],
        ], $overrides));
    }

    public function test_guest_is_redirected_to_login(): void
    {
        auth()->logout();

        $this->get(route('monitor-reports.index'))->assertRedirect(route('login'));
        $this->get(route('monitor-reports.show', 1))->assertRedirect(route('login'));
    }

    public function test_empty_index(): void
    {
        $this->get(route('monitor-reports.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('MonitorReports/Index')
                ->where('days', 90)
                ->where('latest', null)
                ->where('trend', [])
                ->where('grid', ['runs' => [], 'sites' => []])
                ->where('reports', []));
    }

    public function test_days_defaults_to_90_and_rejects_invalid_values(): void
    {
        $this->get(route('monitor-reports.index', ['days' => 30]))
            ->assertInertia(fn (Assert $page) => $page->where('days', 30));
        $this->get(route('monitor-reports.index', ['days' => 400]))
            ->assertInertia(fn (Assert $page) => $page->where('days', 400));
        $this->get(route('monitor-reports.index', ['days' => 45]))
            ->assertInertia(fn (Assert $page) => $page->where('days', 90));
        $this->get(route('monitor-reports.index', ['days' => 'abc']))
            ->assertInertia(fn (Assert $page) => $page->where('days', 90));
    }

    public function test_latest_ignores_partial_runs_and_the_period(): void
    {
        $old = $this->report([], ['run_at' => now()->subDays(200), 'verdict' => 'old']);
        $this->report([], ['scope' => 'site', 'run_at' => now()->subDay()]);

        $this->get(route('monitor-reports.index', ['days' => 30]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('latest.id', $old->id)
                ->where('latest.verdict', 'old')
                ->where('latest.counts', ['crit' => 0, 'high' => 0, 'warn' => 0, 'info' => 0])
                ->has('latest.run_id')
                ->missing('latest.payload')
                ->where('trend', []));
    }

    public function test_trend_has_only_full_runs_in_period_oldest_first(): void
    {
        $newer = $this->report([], ['run_at' => now()->subDays(2), 'counts' => ['crit' => 3]]);
        $older = $this->report([], ['run_at' => now()->subDays(10)]);
        $this->report([], ['run_at' => now()->subDays(40)]);
        $this->report([], ['scope' => 'site', 'run_at' => now()->subDays(3)]);

        $this->get(route('monitor-reports.index', ['days' => 30]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('trend', 2)
                ->where('trend.0.id', $older->id)
                ->where('trend.1.id', $newer->id)
                ->where('trend.1.counts', ['crit' => 3, 'high' => 0, 'warn' => 0, 'info' => 0])
                ->has('trend.1.run_at'));
    }

    public function test_grid_aligns_statuses_with_runs_and_sorts_rows(): void
    {
        $site = Site::factory()->create(['team_id' => $this->team->id, 'alias' => 'bravo']);

        $first = $this->report(['alpha' => 'ok', 'bravo' => 'ok', 'delta' => 'crit'], ['run_at' => now()->subDays(3)]);
        $second = $this->report(['alpha' => 'ok', 'bravo' => 'crit', 'charlie' => 'weird'], ['run_at' => now()->subDays(2)]);
        $third = $this->report(['alpha' => 'warn', 'bravo' => 'crit', 'charlie' => 'ok', 'echo' => 'high'], ['run_at' => now()->subDay()]);
        $this->report(['partial' => 'crit'], ['scope' => 'site', 'run_at' => now()]);

        $this->get(route('monitor-reports.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('grid.runs.0.id', $first->id)
                ->where('grid.runs.1.id', $second->id)
                ->where('grid.runs.2.id', $third->id)
                ->has('grid.runs', 3)
                ->where('grid.sites', [
                    ['alias' => 'bravo', 'site_id' => $site->id, 'statuses' => ['ok', 'crit', 'crit']],
                    ['alias' => 'echo', 'site_id' => null, 'statuses' => [null, null, 'high']],
                    ['alias' => 'alpha', 'site_id' => null, 'statuses' => ['ok', 'ok', 'warn']],
                    ['alias' => 'charlie', 'site_id' => null, 'statuses' => [null, 'weird', 'ok']],
                    ['alias' => 'delta', 'site_id' => null, 'statuses' => ['crit', null, null]],
                ]));
    }

    public function test_grid_is_capped_at_the_30_latest_full_runs(): void
    {
        $runs = [];
        for ($i = 0; $i < 32; $i++) {
            $runs[] = $this->report(['alpha' => 'ok'], ['run_at' => now()->subDays(40 - $i)]);
        }

        $this->get(route('monitor-reports.index', ['days' => 400]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('grid.runs', 30)
                ->where('grid.runs.0.id', $runs[2]->id)
                ->where('grid.runs.29.id', $runs[31]->id)
                ->has('grid.sites', 1)
                ->has('grid.sites.0.statuses', 30));
    }

    public function test_reports_lists_full_and_partial_runs_newest_first_with_site_count(): void
    {
        $full = $this->report(['alpha' => 'ok', 'bravo' => 'ok'], ['run_at' => now()->subDays(5)]);
        $partial = $this->report(['alpha' => 'ok'], ['scope' => 'site', 'run_at' => now()->subDay()]);
        $this->report([], ['run_at' => now()->subDays(100)]);

        $this->get(route('monitor-reports.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('reports', 2)
                ->where('reports.0.id', $partial->id)
                ->where('reports.0.site_count', 1)
                ->where('reports.0.scope', 'site')
                ->where('reports.1.id', $full->id)
                ->where('reports.1.site_count', 2)
                ->missing('reports.0.payload'));
    }

    public function test_show_exposes_todo_and_sites_with_their_metrics(): void
    {
        $site = Site::factory()->create(['team_id' => $this->team->id, 'alias' => 'alpha']);
        $report = $this->report(['alpha' => 'crit', 'bravo' => 'ok']);
        $report->update(['payload' => array_merge($report->payload, [
            'todo' => [['site' => 'alpha', 'severity' => 'CRIT', 'code' => 'X1', 'title' => 'Fix it', 'status' => 'new', 'extra' => 'dropped']],
        ])]);

        $this->get(route('monitor-reports.show', $report))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('MonitorReports/Show')
                ->where('report.id', $report->id)
                ->where('report.todo', [['site' => 'alpha', 'severity' => 'CRIT', 'code' => 'X1', 'title' => 'Fix it', 'status' => 'new']])
                ->where('report.sites', [
                    ['alias' => 'alpha', 'site_id' => $site->id, 'status' => 'crit', 'counts' => ['crit' => 1, 'high' => 0, 'warn' => 2, 'info' => 0], 'metrics' => ['ttfb' => 123]],
                    ['alias' => 'bravo', 'site_id' => null, 'status' => 'ok', 'counts' => ['crit' => 1, 'high' => 0, 'warn' => 2, 'info' => 0], 'metrics' => ['ttfb' => 123]],
                ])
                ->missing('report.payload')
                ->where('previous', null)
                ->where('next', null));
    }

    public function test_show_links_previous_and_next_of_the_same_scope(): void
    {
        $first = $this->report([], ['run_at' => now()->subDays(3)]);
        $middle = $this->report([], ['run_at' => now()->subDays(2)]);
        $last = $this->report([], ['run_at' => now()->subDay()]);
        $this->report([], ['scope' => 'site', 'run_at' => now()->subHours(40)]);

        $this->get(route('monitor-reports.show', $middle))
            ->assertInertia(fn (Assert $page) => $page
                ->where('previous.id', $first->id)
                ->where('next.id', $last->id)
                ->has('previous.run_at')
                ->has('next.run_at'));

        $this->get(route('monitor-reports.show', $first))
            ->assertInertia(fn (Assert $page) => $page->where('previous', null)->where('next.id', $middle->id));
    }

    public function test_other_team_report_is_a_404(): void
    {
        $foreign = $this->report([], [], Team::factory()->create());

        $this->get(route('monitor-reports.show', $foreign))->assertNotFound();
    }

    public function test_index_never_shows_another_teams_reports_or_sites(): void
    {
        $other = Team::factory()->create();
        Site::factory()->create(['team_id' => $other->id, 'alias' => 'alpha']);
        $this->report(['alpha' => 'crit', 'zulu' => 'crit'], ['run_at' => now()->subDay()], $other);
        $mine = $this->report(['alpha' => 'ok'], ['run_at' => now()->subDays(2)]);

        $this->get(route('monitor-reports.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('latest.id', $mine->id)
                ->has('trend', 1)
                ->has('reports', 1)
                ->has('grid.runs', 1)
                ->where('grid.sites', [['alias' => 'alpha', 'site_id' => null, 'statuses' => ['ok']]]));

        $this->get(route('monitor-reports.show', $mine))
            ->assertInertia(fn (Assert $page) => $page->where('next', null)->where('previous', null)
                ->where('report.sites.0.site_id', null));
    }

    public function test_show_metrics_is_null_when_the_site_has_none_and_keeps_free_keys(): void
    {
        $report = $this->report([], ['site_aliases' => ['alpha', 'bravo'], 'payload' => ['todo' => [], 'sites' => [
            ['alias' => 'alpha', 'status' => 'ok', 'metrics' => ['search_clicks_28d' => 1200, 'search_clicks_prev_28d' => 1000, 'bing_clicks_28d' => 200, 'gsc_clicks_28d' => 1000]],
            ['alias' => 'bravo', 'status' => 'ok'],
        ]]]);

        $this->get(route('monitor-reports.show', $report))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('report.sites.0.metrics', ['search_clicks_28d' => 1200, 'search_clicks_prev_28d' => 1000, 'bing_clicks_28d' => 200, 'gsc_clicks_28d' => 1000])
                ->where('report.sites.1.metrics', null));
    }
}
