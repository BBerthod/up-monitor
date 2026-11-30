<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Http\Requests\SiteKpiHistoryRequest;
use App\Http\Requests\StoreMonitorReportRequest;
use App\Models\MonitorReport;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Services\MonitorReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonitorReportApiTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithTeam(): User
    {
        return User::factory()->create(['team_id' => Team::factory()->create()->id]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function body(array $overrides = []): array
    {
        return array_merge([
            'run_id' => '2026-11-10T06-00-00Z',
            'run_at' => now()->subHour()->toIso8601String(),
            'scope' => 'all',
            'organization' => 'example-org',
            'verdict' => 'warning',
            'counts' => ['crit' => 1, 'high' => 2, 'warn' => 3, 'info' => 4],
            'artifact_url' => 'https://example.com/reports/run-1.html',
            'todo' => [
                ['site' => 'alpha', 'severity' => 'CRIT', 'code' => 'ssl_expiry', 'title' => 'Certificate expires soon', 'status' => 'open'],
            ],
            'sites' => [
                ['alias' => 'alpha', 'status' => 'critical', 'counts' => ['crit' => 1, 'high' => 0, 'warn' => 0, 'info' => 0], 'metrics' => ['ttfb_ms' => 420, 'ok' => true, 'note' => null]],
                ['alias' => 'beta', 'status' => 'ok'],
                ['alias' => 'alpha', 'status' => 'critical'],
            ],
        ], $overrides);
    }

    // ── POST ──────────────────────────────────────────

    public function test_store_requires_authentication(): void
    {
        $this->postJson(route('api.monitor-reports.store'), $this->body())->assertUnauthorized();
    }

    public function test_store_creates_report_and_fills_team_under_sanctum(): void
    {
        $user = $this->createUserWithTeam();
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson(route('api.monitor-reports.store'), $this->body());

        $response->assertCreated();
        $response->assertJsonPath('data.run_id', '2026-11-10T06-00-00Z');
        $response->assertJsonPath('data.counts.high', 2);
        $this->assertSame(1, MonitorReport::withoutGlobalScopes()->count());

        $report = MonitorReport::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($user->team_id, $report->team_id);
        $this->assertSame(['alpha', 'beta'], $report->site_aliases);
        $this->assertCount(3, $report->payload['sites']);
        // jsonb does not keep key order: compare as a map.
        $this->assertEquals(['crit' => 0, 'high' => 0, 'warn' => 0, 'info' => 0], $report->payload['sites'][1]['counts']);
        $this->assertSame('ssl_expiry', $report->payload['todo'][0]['code']);
    }

    public function test_store_defaults_missing_counts_to_zero(): void
    {
        Sanctum::actingAs($this->createUserWithTeam(), ['*']);

        $this->postJson(route('api.monitor-reports.store'), $this->body(['counts' => ['crit' => 2]]))
            ->assertCreated()
            ->assertJsonPath('data.counts', ['crit' => 2, 'high' => 0, 'warn' => 0, 'info' => 0]);
    }

    public function test_second_post_of_same_run_id_updates_the_single_row(): void
    {
        Sanctum::actingAs($this->createUserWithTeam(), ['*']);

        $this->postJson(route('api.monitor-reports.store'), $this->body())->assertCreated();
        $this->postJson(route('api.monitor-reports.store'), $this->body(['verdict' => 'ok', 'sites' => [['alias' => 'gamma', 'status' => 'ok']]]))
            ->assertOk()
            ->assertJsonPath('data.verdict', 'ok');

        $this->assertSame(1, MonitorReport::withoutGlobalScopes()->count());
        $report = MonitorReport::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('ok', $report->verdict);
        $this->assertSame(['gamma'], $report->site_aliases);
    }

    public function test_team_id_in_body_is_ignored(): void
    {
        $user = $this->createUserWithTeam();
        $other = Team::factory()->create();
        Sanctum::actingAs($user, ['*']);

        $this->postJson(route('api.monitor-reports.store'), $this->body(['team_id' => $other->id]))->assertCreated();

        $this->assertSame($user->team_id, MonitorReport::withoutGlobalScopes()->firstOrFail()->team_id);
    }

    public function test_same_run_id_in_two_teams_creates_two_rows(): void
    {
        Sanctum::actingAs($this->createUserWithTeam(), ['*']);
        $this->postJson(route('api.monitor-reports.store'), $this->body())->assertCreated();

        Sanctum::actingAs($this->createUserWithTeam(), ['*']);
        $this->postJson(route('api.monitor-reports.store'), $this->body())->assertCreated();

        $this->assertSame(2, MonitorReport::withoutGlobalScopes()->count());
    }

    public function test_store_rejects_invalid_input(): void
    {
        Sanctum::actingAs($this->createUserWithTeam(), ['*']);

        $this->postJson(route('api.monitor-reports.store'), $this->body(['run_id' => 'bad id/with space']))
            ->assertUnprocessable()->assertJsonValidationErrors('run_id');

        $this->postJson(route('api.monitor-reports.store'), $this->body(['run_id' => str_repeat('a', 65)]))
            ->assertUnprocessable()->assertJsonValidationErrors('run_id');

        $this->postJson(route('api.monitor-reports.store'), $this->body(['todo' => [['site' => 'a', 'severity' => 'WARN', 'title' => 't']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('todo.0.severity');

        $this->postJson(route('api.monitor-reports.store'), $this->body(['artifact_url' => 'http://example.com/r.html']))
            ->assertUnprocessable()->assertJsonValidationErrors('artifact_url');

        $todo = array_fill(0, 201, ['site' => 'a', 'severity' => 'HIGH', 'title' => 't']);
        $this->postJson(route('api.monitor-reports.store'), $this->body(['todo' => $todo]))
            ->assertUnprocessable()->assertJsonValidationErrors('todo');

        $this->postJson(route('api.monitor-reports.store'), $this->body(['sites' => [['alias' => 'a', 'status' => 'ok', 'metrics' => ['nested' => ['x' => 1]]]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('sites.0.metrics');

        $this->assertSame(0, MonitorReport::withoutGlobalScopes()->count());
    }

    public function test_store_bounds_metrics_run_at_and_body_size(): void
    {
        Sanctum::actingAs($this->createUserWithTeam(), ['*']);

        $withMetrics = fn (array $metrics) => $this->body(['sites' => [['alias' => 'a', 'status' => 'ok', 'metrics' => $metrics]]]);

        $this->postJson(route('api.monitor-reports.store'), $withMetrics(['note' => str_repeat('x', 10000)]))
            ->assertUnprocessable()->assertJsonValidationErrors('sites.0.metrics');
        $this->postJson(route('api.monitor-reports.store'), $withMetrics(['Bad Key' => 1]))
            ->assertUnprocessable()->assertJsonValidationErrors('sites.0.metrics');
        $this->postJson(route('api.monitor-reports.store'), $withMetrics([str_repeat('k', 65) => 1]))
            ->assertUnprocessable()->assertJsonValidationErrors('sites.0.metrics');
        $this->postJson(route('api.monitor-reports.store'), $withMetrics(['ok_key' => str_repeat('x', 255), 'n' => 1.5, 'b' => false, 'z' => null]))
            ->assertCreated();

        $this->postJson(route('api.monitor-reports.store'), $this->body(['run_id' => 'r-future', 'run_at' => '2999-01-01T00:00:00Z']))
            ->assertUnprocessable()->assertJsonValidationErrors('run_at');
        $this->postJson(route('api.monitor-reports.store'), $this->body(['run_id' => 'r-past', 'run_at' => '2019-12-31T00:00:00Z']))
            ->assertUnprocessable()->assertJsonValidationErrors('run_at');

        // 200 sites x 40 metrics x 255 chars is individually valid but far above 256 KB.
        $metrics = [];
        foreach (range(1, 40) as $i) {
            $metrics["m{$i}"] = str_repeat('x', 255);
        }
        $sites = array_map(fn (int $i) => ['alias' => "s{$i}", 'status' => 'ok', 'metrics' => $metrics], range(1, 200));
        $this->postJson(route('api.monitor-reports.store'), $this->body(['run_id' => 'r-big', 'sites' => $sites]))
            ->assertUnprocessable()->assertJsonValidationErrors('body');
    }

    public function test_store_accepts_a_realistic_report(): void
    {
        Sanctum::actingAs($this->createUserWithTeam(), ['*']);

        $sites = array_map(fn (int $i) => [
            'alias' => "site-{$i}", 'status' => 'ok',
            'counts' => ['crit' => 0, 'high' => 1, 'warn' => 2, 'info' => 3],
            'metrics' => ['ttfb_ms' => 300 + $i, 'ssl_days' => 60, 'note' => str_repeat('n', 120)],
        ], range(1, 18));
        $todo = array_map(fn (int $i) => ['site' => "site-{$i}", 'severity' => 'HIGH', 'code' => 'x', 'title' => str_repeat('t', 200), 'status' => 'open'], range(1, 12));

        $this->postJson(route('api.monitor-reports.store'), $this->body(['sites' => $sites, 'todo' => $todo]))->assertCreated();
    }

    public function test_run_id_and_metric_key_regexes_refuse_a_trailing_newline(): void
    {
        // The TrimStrings middleware would strip the newline over HTTP: check the rules themselves.
        $runId = Validator::make(['run_id' => "abc\n"], ['run_id' => (new StoreMonitorReportRequest)->rules()['run_id']]);
        $this->assertTrue($runId->fails());

        $metric = Validator::make(
            ['sites' => [['metrics' => ["key\n" => 1]]]],
            ['sites.*.metrics' => (new StoreMonitorReportRequest)->rules()['sites.*.metrics']],
        );
        $this->assertTrue($metric->fails());

        $kpi = Validator::make(['metrics' => "gsc.clicks\n"], ['metrics' => (new SiteKpiHistoryRequest)->rules()['metrics']]);
        $this->assertTrue($kpi->fails());
    }

    public function test_concurrent_first_sends_fall_back_to_an_update(): void
    {
        $team = Team::factory()->create();
        $data = [
            'run_id' => 'race-1', 'run_at' => now()->toIso8601String(), 'scope' => 'all',
            'verdict' => 'ok', 'sites' => [['alias' => 'alpha', 'status' => 'ok']],
        ];

        // Simulates a rival request committing its row between our firstOrNew and our insert.
        $service = new class extends MonitorReportService
        {
            private bool $rivalInserted = false;

            protected function persist(MonitorReport $report): void
            {
                if (! $this->rivalInserted) {
                    $this->rivalInserted = true;
                    MonitorReport::factory()->create(['team_id' => $report->team_id, 'run_id' => $report->run_id, 'verdict' => 'rival']);
                }

                parent::persist($report);
            }
        };

        [$report, $created] = $service->upsert($team->id, $data);

        $this->assertFalse($created);
        $this->assertSame(1, MonitorReport::withoutGlobalScopes()->count());
        $this->assertSame('ok', $report->fresh()->verdict);
        $this->assertSame(['alpha'], $report->fresh()->site_aliases);
    }

    // ── GET list ──────────────────────────────────────

    public function test_index_is_team_scoped_ordered_and_has_no_payload(): void
    {
        $user = $this->createUserWithTeam();
        $other = $this->createUserWithTeam();

        $older = MonitorReport::factory()->create(['team_id' => $user->team_id, 'run_at' => now()->subDays(2)]);
        $newer = MonitorReport::factory()->create(['team_id' => $user->team_id, 'run_at' => now()->subDay()]);
        MonitorReport::factory()->create(['team_id' => $other->team_id]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson(route('api.monitor-reports.index'));

        $response->assertOk();
        $this->assertSame([$newer->id, $older->id], array_column($response->json('data'), 'id'));
        $this->assertArrayNotHasKey('payload', $response->json('data.0'));
    }

    public function test_index_filters_by_site_limit_and_since(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->create(['team_id' => $user->team_id, 'alias' => 'alpha']);

        $match = MonitorReport::factory()->create(['team_id' => $user->team_id, 'site_aliases' => ['alpha', 'beta'], 'run_at' => now()->subDay()]);
        $matchOld = MonitorReport::factory()->create(['team_id' => $user->team_id, 'site_aliases' => ['alpha'], 'run_at' => now()->subDays(20)]);
        MonitorReport::factory()->create(['team_id' => $user->team_id, 'site_aliases' => ['beta']]);
        MonitorReport::factory()->create(['team_id' => $user->team_id, 'site_aliases' => ['alphabet']]);

        Sanctum::actingAs($user, ['*']);

        $bySite = $this->getJson(route('api.monitor-reports.index', ['site' => $site->id]));
        $bySite->assertOk();
        $this->assertSame([$match->id, $matchOld->id], array_column($bySite->json('data'), 'id'));

        $limited = $this->getJson(route('api.monitor-reports.index', ['site' => $site->id, 'limit' => 1]));
        $this->assertCount(1, $limited->json('data'));

        $since = $this->getJson(route('api.monitor-reports.index', ['site' => $site->id, 'since' => now()->subDays(5)->toDateString()]));
        $this->assertSame([$match->id], array_column($since->json('data'), 'id'));

        $this->getJson(route('api.monitor-reports.index', ['limit' => 101]))->assertUnprocessable();
        $this->getJson(route('api.monitor-reports.index', ['limit' => 0]))->assertUnprocessable();
    }

    public function test_index_site_of_another_team_or_unknown_is_404(): void
    {
        $user = $this->createUserWithTeam();
        $foreignSite = Site::factory()->create(['team_id' => $this->createUserWithTeam()->team_id]);

        Sanctum::actingAs($user, ['*']);

        $this->getJson(route('api.monitor-reports.index', ['site' => $foreignSite->id]))->assertNotFound();
        $this->getJson(route('api.monitor-reports.index', ['site' => 999999]))->assertNotFound();
    }

    // ── GET detail ────────────────────────────────────

    public function test_show_returns_payload(): void
    {
        $user = $this->createUserWithTeam();
        $report = MonitorReport::factory()->create([
            'team_id' => $user->team_id,
            'payload' => ['todo' => [], 'sites' => [['alias' => 'alpha', 'status' => 'ok']]],
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->getJson(route('api.monitor-reports.show', $report))
            ->assertOk()
            ->assertJsonPath('data.payload.sites.0.alias', 'alpha');
    }

    public function test_show_other_team_report_is_404(): void
    {
        $report = MonitorReport::factory()->create(['team_id' => $this->createUserWithTeam()->team_id]);

        Sanctum::actingAs($this->createUserWithTeam(), ['*']);

        $this->getJson(route('api.monitor-reports.show', $report))->assertNotFound();
    }

    public function test_recent_for_site_exposes_the_site_metrics_bag(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->create(['team_id' => $user->team_id, 'alias' => 'alpha']);
        MonitorReport::factory()->create([
            'team_id' => $user->team_id,
            'site_aliases' => ['alpha', 'bravo'],
            'payload' => ['todo' => [], 'sites' => [
                ['alias' => 'bravo', 'status' => 'ok', 'metrics' => ['x' => 1]],
                ['alias' => 'alpha', 'status' => 'ok', 'metrics' => ['search_clicks_28d' => 1200, 'bing_clicks_28d' => 200]],
            ]],
        ]);

        $rows = app(MonitorReportService::class)->recentForSite($site);

        // jsonb does not keep key order.
        $this->assertEquals(['search_clicks_28d' => 1200, 'bing_clicks_28d' => 200], $rows[0]['site_metrics']);

        $bare = Site::factory()->create(['team_id' => $user->team_id, 'alias' => 'charlie']);
        MonitorReport::factory()->create(['team_id' => $user->team_id, 'site_aliases' => ['charlie'], 'payload' => ['todo' => [], 'sites' => [['alias' => 'charlie', 'status' => 'ok']]]]);

        $this->assertNull(app(MonitorReportService::class)->recentForSite($bare)[0]['site_metrics']);
    }
}
