<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\KpiSnapshot;
use App\Models\MonitorReport;
use App\Models\SeoDaily;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Props added to Sites/Show for the KPI curves and the /monitor history.
 */
class SiteShowKpiHistoryPropsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    private function actingUserAndSite(): array
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id, 'role' => 'member']);
        $this->actingAs($user);
        $site = Site::factory()->for($team)->create(['alias' => 'alpha', 'primary_domain' => 'example.com', 'domains' => ['example.com']]);

        return [$team, $site];
    }

    public function test_show_exposes_kpi_history_and_monitor_reports(): void
    {
        [$team, $site] = $this->actingUserAndSite();

        foreach ([['gsc', 'clicks_28d', 28], ['amazon', 'earnings_30d', 30], ['gsc', 'impressions_28d', 28]] as [$source, $metric, $period]) {
            KpiSnapshot::factory()->create([
                'site' => 'example.com', 'site_id' => $site->id, 'source' => $source, 'metric' => $metric,
                'value' => 5, 'period_days' => $period, 'captured_at' => now()->subDay(),
            ]);
        }

        MonitorReport::factory()->create([
            'team_id' => $team->id,
            'site_aliases' => ['alpha'],
            'payload' => ['todo' => [], 'sites' => [['alias' => 'alpha', 'status' => 'warning', 'counts' => ['crit' => 0, 'high' => 1, 'warn' => 0, 'info' => 0], 'metrics' => ['search_clicks_28d' => 900, 'bing_clicks_28d' => 100]]]],
        ]);
        MonitorReport::factory()->create(['team_id' => $team->id, 'site_aliases' => ['beta']]);

        $this->get(route('sites.show', $site))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('kpiDays', 90)
                ->where('kpiHistory.days', 90)
                ->has('kpiHistory.series', 2)
                ->where('kpiHistory.series.0.key', 'amazon.earnings_30d')
                ->where('kpiHistory.series.1.key', 'gsc.clicks_28d')
                ->has('monitorReports', 1)
                ->where('monitorReports.0.site_status', 'warning')
                ->where('monitorReports.0.site_counts.high', 1)
                ->where('monitorReports.0.site_metrics', ['search_clicks_28d' => 900, 'bing_clicks_28d' => 100])
                ->has('monitorReports.0.artifact_url'));
    }

    public function test_show_exposes_the_ga4_engagement_rate_series(): void
    {
        [, $site] = $this->actingUserAndSite();

        KpiSnapshot::factory()->create([
            'site' => 'example.com', 'site_id' => $site->id, 'source' => 'ga4', 'metric' => 'engagement_rate_28d',
            'value' => 0.69, 'period_days' => 28, 'captured_at' => now()->subDay(),
        ]);

        $this->get(route('sites.show', $site))
            ->assertInertia(fn ($page) => $page
                ->has('kpiHistory.series', 1)
                ->where('kpiHistory.series.0.key', 'ga4.engagement_rate_28d')
                ->where('kpiHistory.series.0.source', 'ga4')
                ->where('kpiHistory.series.0.metric', 'engagement_rate_28d')
                ->where('kpiHistory.series.0.period_days', 28)
                ->where('kpiHistory.series.0.points.0.value', 0.69));
    }

    public function test_kpi_days_accepts_30_90_400_and_falls_back_to_90(): void
    {
        [, $site] = $this->actingUserAndSite();

        $this->get(route('sites.show', ['site' => $site, 'kpi_days' => 30]))
            ->assertInertia(fn ($page) => $page->where('kpiDays', 30)->where('kpiHistory.days', 30));
        $this->get(route('sites.show', ['site' => $site, 'kpi_days' => 400]))
            ->assertInertia(fn ($page) => $page->where('kpiDays', 400));
        $this->get(route('sites.show', ['site' => $site, 'kpi_days' => 7]))
            ->assertInertia(fn ($page) => $page->where('kpiDays', 90)->where('kpiHistory.days', 90));
    }

    public function test_kpi_history_is_empty_when_another_team_declares_the_same_hostname(): void
    {
        [, $site] = $this->actingUserAndSite();
        $other = Site::factory()->create(['team_id' => Team::factory()->create()->id, 'primary_domain' => 'example.com', 'domains' => ['example.com']]);
        KpiSnapshot::factory()->create([
            'site' => 'example.com', 'site_id' => $other->id, 'source' => 'gsc', 'metric' => 'clicks_28d',
            'value' => 5, 'period_days' => 28, 'captured_at' => now()->subDay(),
        ]);

        $this->get(route('sites.show', $site))
            ->assertInertia(fn ($page) => $page->has('kpiHistory.series', 0));
    }

    public function test_monitor_reports_is_empty_without_matching_report(): void
    {
        [, $site] = $this->actingUserAndSite();

        $this->get(route('sites.show', $site))
            ->assertInertia(fn ($page) => $page->has('monitorReports', 0)->has('kpiHistory.series', 0));
    }

    public function test_show_exposes_the_daily_google_plus_bing_series(): void
    {
        [, $site] = $this->actingUserAndSite();
        $this->travelTo('2026-11-14 12:00:00');

        foreach (['2026-11-10', '2026-11-11'] as $day) {
            SeoDaily::factory()->create(['site_id' => $site->id, 'engine' => 'google', 'day' => $day, 'clicks' => 10]);
            SeoDaily::factory()->bing()->create(['site_id' => $site->id, 'day' => $day, 'clicks' => 3]);
        }
        // Google runs ahead of Bing: the curve stops on the last common day.
        SeoDaily::factory()->create(['site_id' => $site->id, 'engine' => 'google', 'day' => '2026-11-12', 'clicks' => 10]);

        $this->get(route('sites.show', $site))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('searchClicksDaily', 2)
                ->where('searchClicksDaily.0', ['day' => '2026-11-10', 'clicks' => 13, 'google' => 10, 'bing' => 3])
                ->where('searchClicksDaily.1.day', '2026-11-11'));
    }

    public function test_search_clicks_daily_is_empty_without_seo_rows(): void
    {
        [, $site] = $this->actingUserAndSite();

        $this->get(route('sites.show', $site))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('searchClicksDaily', []));
    }
}
