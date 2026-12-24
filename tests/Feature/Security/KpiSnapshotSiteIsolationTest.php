<?php

namespace Tests\Feature\Security;

use App\Enums\InsightType;
use App\Enums\KpiSource;
use App\Enums\ReportFrequency;
use App\Models\Insight;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Services\HealthDropDetector;
use App\Services\HealthScoreService;
use App\Services\SiteReportService;
use App\Services\WhatChangedService;
use Carbon\Carbon;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Two teams register a site on the same primary domain. KPI snapshots are
 * keyed by host name, so before site_id every reader of team B served the
 * numbers collected for team A. Each surface must now read its own site's
 * rows only, and a row with no site_id must reach no site at all.
 */
class KpiSnapshotSiteIsolationTest extends TestCase
{
    use RefreshDatabase;

    /** 2026-09-21 is a Monday: the weekly report covers 14 → 21 September. */
    private const REFERENCE = '2026-09-21 10:00:00';

    private const CAPTURED_AT = '2026-09-16 00:00:00';

    private User $userA;

    private User $userB;

    private Site $siteA;

    private Site $siteB;

    private Monitor $monitorA;

    private Monitor $monitorB;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::REFERENCE));
        Cache::flush();
        $this->withoutMiddleware(PreventRequestForgery::class);

        $teamA = Team::factory()->create();
        $teamB = Team::factory()->create();
        $this->userA = User::factory()->create(['team_id' => $teamA->id]);
        $this->userB = User::factory()->create(['team_id' => $teamB->id]);

        $this->siteA = Site::factory()->for($teamA)->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
        $this->siteB = Site::factory()->for($teamB)->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);

        $this->monitorA = Monitor::factory()->for($teamA)->create(['site_id' => $this->siteA->id, 'url' => 'https://example.com']);
        $this->monitorB = Monitor::factory()->for($teamB)->create(['site_id' => $this->siteB->id, 'url' => 'https://example.com']);

        foreach ([
            [KpiSource::GSC, 'clicks_28d', 100],
            [KpiSource::GSC, 'impressions_28d', 4000],
            [KpiSource::GSC, 'position_28d', 7.5],
            [KpiSource::GA4, 'users_28d', 300],
            [KpiSource::TTFB, 'ttfb_p95_ms', 250],
        ] as [$source, $metric, $value]) {
            $this->snapshot($this->siteA->id, $source, $metric, $value);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function snapshot(?int $siteId, KpiSource $source, string $metric, float $value): KpiSnapshot
    {
        return KpiSnapshot::factory()->create([
            'site' => 'example.com',
            'site_id' => $siteId,
            'source' => $source->value,
            'metric' => $metric,
            'value' => $value,
            'period_days' => 28,
            'captured_at' => self::CAPTURED_AT,
        ]);
    }

    public function test_kpi_history_api_serves_each_team_its_own_rows_only(): void
    {
        Sanctum::actingAs($this->userA, ['*']);
        $this->getJson(route('api.sites.kpis', ['site' => $this->siteA->id, 'metrics' => 'gsc.clicks_28d']))
            ->assertOk()
            ->assertJsonCount(1, 'data.series')
            ->assertJsonPath('data.series.0.points.0.value', 100);

        Sanctum::actingAs($this->userB, ['*']);
        $this->getJson(route('api.sites.kpis', $this->siteB))
            ->assertOk()
            ->assertJsonCount(0, 'data.series');
    }

    public function test_site_resource_kpis_are_empty_for_the_other_team(): void
    {
        Sanctum::actingAs($this->userA, ['*']);
        $this->getJson(route('api.sites.show', $this->siteA))
            ->assertOk()
            ->assertJsonPath('data.kpis.gsc_clicks_28d', 100)
            ->assertJsonPath('data.kpis.ttfb_p95_ms', 250);

        Sanctum::actingAs($this->userB, ['*']);
        $this->getJson(route('api.sites.show', $this->siteB))
            ->assertOk()
            ->assertJsonPath('data.kpis.gsc_clicks_28d', null)
            ->assertJsonPath('data.kpis.ga4_users_28d', null)
            ->assertJsonPath('data.kpis.ttfb_p95_ms', null);
    }

    public function test_cockpit_seo_block_is_empty_for_the_other_team(): void
    {
        $this->actingAs($this->userA)->get(route('sites.show', $this->siteA))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('cockpit.seo.gsc.clicks_28d', 100)
                ->where('cockpit.seo.ga4.users_28d', 300)
            );

        $this->actingAs($this->userB)->get(route('sites.show', $this->siteB))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('cockpit.seo.gsc', null)
                ->where('cockpit.seo.ga4', null)
            );
    }

    public function test_kpi_trends_page_is_empty_for_the_other_team(): void
    {
        $this->actingAs($this->userA)->get(route('kpi-trends.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sites.0.kpis.gsc_clicks_28d', 100)
            );

        Cache::flush();

        $this->actingAs($this->userB)->get(route('kpi-trends.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sites.0.kpis.gsc_clicks_28d', null)
                ->where('sites.0.kpis.ga4_users_28d', null)
            );
    }

    public function test_report_has_no_search_or_analytics_section_for_the_other_team(): void
    {
        $service = app(SiteReportService::class);

        $reportA = $service->generate($this->siteA, ReportFrequency::WEEKLY);
        $this->assertSame(100.0, $reportA['gsc']['clicks']);
        $this->assertSame(300.0, $reportA['ga4']['users']);

        $reportB = $service->generate($this->siteB, ReportFrequency::WEEKLY);
        $this->assertNull($reportB['gsc']);
        $this->assertNull($reportB['ga4']);
    }

    public function test_health_score_ttfb_is_only_available_to_the_owner(): void
    {
        $service = app(HealthScoreService::class);

        $this->assertTrue($service->scoreForMonitor($this->monitorA)['breakdown']['ttfb']['available']);
        $this->assertFalse($service->scoreForMonitor($this->monitorB)['breakdown']['ttfb']['available']);
    }

    public function test_a_row_without_site_id_is_served_to_no_site(): void
    {
        KpiSnapshot::query()->delete();
        $this->snapshot(null, KpiSource::GSC, 'clicks_28d', 999);

        foreach ([[$this->userA, $this->siteA], [$this->userB, $this->siteB]] as [$user, $site]) {
            Sanctum::actingAs($user, ['*']);

            $this->getJson(route('api.sites.kpis', $site))
                ->assertOk()
                ->assertJsonCount(0, 'data.series');
            $this->getJson(route('api.sites.show', $site))
                ->assertOk()
                ->assertJsonPath('data.kpis.gsc_clicks_28d', null);
            $this->assertNull(app(SiteReportService::class)->generate($site, ReportFrequency::WEEKLY)['gsc']);
        }
    }

    public function test_a_monitor_without_a_site_does_not_read_the_seo_trend_of_a_site_on_its_host(): void
    {
        $this->snapshot($this->siteA->id, KpiSource::GSC, 'clicks_28d', 50)
            ->update(['captured_at' => now()->subDays(28)]);
        // A third team, without any site, monitoring A's host.
        $orphanB = Monitor::factory()->for(Team::factory())->create(['site_id' => null, 'url' => 'https://example.com']);
        $service = app(HealthScoreService::class);

        $this->assertNotSame('insufficient_data', $service->scoreForMonitor($this->monitorA)['seo_trend']['level']);
        $this->assertSame('insufficient_data', $service->scoreForMonitor($orphanB)['seo_trend']['level']);
    }

    public function test_a_monitor_without_a_site_reads_only_the_health_scores_written_without_a_site(): void
    {
        // A third team, without any site, monitoring A's host.
        $orphanB = Monitor::factory()->for(Team::factory())->create(['site_id' => null, 'url' => 'https://example.com']);
        $healthScore = fn (?int $siteId, float $value, string $at) => KpiSnapshot::factory()->create([
            'site' => 'example.com',
            'site_id' => $siteId,
            'source' => KpiSource::CUSTOM->value,
            'metric' => 'health_score',
            'value' => $value,
            'period_days' => 1,
            'captured_at' => $at,
            'meta' => ['grade' => $value >= 90 ? 'A' : 'F'],
        ]);
        $detector = app(HealthDropDetector::class);

        // Site A drops from A to F: none of it is B's.
        $healthScore($this->siteA->id, 95, '2026-09-19 00:00:00');
        $healthScore($this->siteA->id, 40, '2026-09-20 00:00:00');

        $this->assertSame(0, $detector->detectForMonitor($orphanB));

        // The orphan's own rows, written without a site, are still read.
        $healthScore(null, 92, '2026-09-19 00:00:00');
        $healthScore(null, 55, '2026-09-20 00:00:00');

        $this->assertSame(1, $detector->detectForMonitor($orphanB));
        $this->assertDatabaseHas('insights', ['monitor_id' => $orphanB->id, 'team_id' => $orphanB->team_id]);
    }

    public function test_what_changed_reads_the_site_even_when_a_monitor_without_a_site_comes_first(): void
    {
        $team = Team::factory()->create();
        $orphan = Monitor::factory()->for($team)->create(['site_id' => null, 'url' => 'https://example.net/pricing']);
        $site = Site::factory()->for($team)->create(['primary_domain' => 'example.net', 'domains' => ['example.net']]);
        Monitor::factory()->for($team)->create(['site_id' => $site->id, 'url' => 'https://example.net']);

        foreach ([['clicks_28d', 200, 100], ['impressions_28d', 5000, 5000]] as [$metric, $current, $previous]) {
            foreach ([[$current, 2], [$previous, 10]] as [$value, $daysAgo]) {
                KpiSnapshot::factory()->create([
                    'site' => 'example.net',
                    'site_id' => $site->id,
                    'source' => KpiSource::GSC->value,
                    'metric' => $metric,
                    'value' => $value,
                    'period_days' => 28,
                    'captured_at' => now()->subDays($daysAgo),
                ]);
            }
        }

        app(WhatChangedService::class)->forTeam($team->load('monitors'));

        $insight = Insight::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('type', InsightType::TRAFFIC_CHANGE->value)
            ->first();

        $this->assertNotNull($insight);
        $this->assertSame($site->id, $insight->site_id);
        $this->assertNotSame($orphan->id, $insight->monitor_id);
    }

    /**
     * A team with a site on example.net whose GA4 users rose 1000 → 1300 this week,
     * plus another team's site on the same host. Returns the users_28d change.
     *
     * @return array<string, mixed>
     */
    private function usersChange(?float $ownEngagement, ?float $otherEngagement): array
    {
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create(['primary_domain' => 'example.net', 'domains' => ['example.net']]);
        Monitor::factory()->for($team)->create(['site_id' => $site->id, 'url' => 'https://example.net']);
        $other = Site::factory()->for(Team::factory())->create(['primary_domain' => 'example.net', 'domains' => ['example.net']]);

        $rows = [[$site->id, 'users_28d', 1300, 2], [$site->id, 'users_28d', 1000, 10]];
        if ($ownEngagement !== null) {
            $rows[] = [$site->id, 'engagement_rate_28d', $ownEngagement, 1];
        }
        if ($otherEngagement !== null) {
            $rows[] = [$other->id, 'engagement_rate_28d', $otherEngagement, 1];
        }

        foreach ($rows as [$siteId, $metric, $value, $daysAgo]) {
            KpiSnapshot::factory()->create([
                'site' => 'example.net',
                'site_id' => $siteId,
                'source' => KpiSource::GA4->value,
                'metric' => $metric,
                'value' => $value,
                'period_days' => 28,
                'captured_at' => now()->subDays($daysAgo),
            ]);
        }

        $change = collect(app(WhatChangedService::class)->forTeam($team->load('monitors'))['changes'])
            ->firstWhere('metric', 'users_28d');
        $this->assertNotNull($change);

        return $change;
    }

    public function test_what_changed_flags_a_bot_like_engagement_read_on_the_sites_own_rows(): void
    {
        $change = $this->usersChange(ownEngagement: 0.8, otherEngagement: null);

        $this->assertTrue($change['likely_non_human']);
        $this->assertEquals(0.8, $change['engagement_rate']);
    }

    public function test_what_changed_ignores_the_engagement_of_another_teams_site_on_the_same_host(): void
    {
        $change = $this->usersChange(ownEngagement: null, otherEngagement: 0.8);

        $this->assertFalse($change['likely_non_human']);
        $this->assertNull($change['engagement_rate']);
    }

    public function test_report_reads_the_engagement_rate_of_the_site_only(): void
    {
        $service = app(SiteReportService::class);
        $usersRow = fn (int $value, string $at) => KpiSnapshot::factory()->create([
            'site' => 'example.com', 'site_id' => $this->siteA->id, 'source' => KpiSource::GA4->value,
            'metric' => 'users_28d', 'value' => $value, 'captured_at' => $at,
        ]);
        // A's users rose 200 → 400 between the previous and the reported week.
        $usersRow(200, '2026-09-09 00:00:00');
        $usersRow(400, '2026-09-17 00:00:00');

        // Bot-like engagement recorded for B's site on the same host: not A's.
        KpiSnapshot::factory()->create([
            'site' => 'example.com', 'site_id' => $this->siteB->id, 'source' => KpiSource::GA4->value,
            'metric' => 'engagement_rate_28d', 'value' => 0.8, 'captured_at' => '2026-09-17 00:00:00',
        ]);

        $this->assertFalse($service->generate($this->siteA, ReportFrequency::WEEKLY)['ga4']['likely_non_human']);

        KpiSnapshot::factory()->create([
            'site' => 'example.com', 'site_id' => $this->siteA->id, 'source' => KpiSource::GA4->value,
            'metric' => 'engagement_rate_28d', 'value' => 0.8, 'captured_at' => '2026-09-17 00:00:00',
        ]);

        $report = $service->generate($this->siteA, ReportFrequency::WEEKLY);
        $this->assertTrue($report['ga4']['likely_non_human']);
        $this->assertEquals(0.8, $report['ga4']['engagement_rate']);
    }

    public function test_deleting_a_site_keeps_its_history_detached(): void
    {
        $row = KpiSnapshot::query()->where('metric', 'clicks_28d')->firstOrFail();

        $this->siteA->delete();

        $this->assertDatabaseHas('kpi_snapshots', ['id' => $row->id, 'site_id' => null, 'site' => 'example.com']);

        Sanctum::actingAs($this->userB, ['*']);
        $this->getJson(route('api.sites.kpis', $this->siteB))
            ->assertOk()
            ->assertJsonCount(0, 'data.series');
    }
}
