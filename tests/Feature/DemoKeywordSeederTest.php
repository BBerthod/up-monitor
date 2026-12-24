<?php

namespace Tests\Feature;

use App\Models\KpiSnapshot;
use App\Models\SearchEngineUpdate;
use App\Models\SerpSnapshot;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Services\SiteKpiHistoryService;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DemoKeywordSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seeder_populates_keyword_tracking_and_can_run_twice(): void
    {
        $this->freezeSecond();
        Http::preventStrayRequests();
        $this->app->instance('env', 'local');
        $team = Team::factory()->create();
        User::factory()->create(['team_id' => $team->id]);
        $this->seed(DemoSeeder::class);
        $site = Site::query()->where('alias', 'alpha')->firstOrFail();
        $this->assertSame(60, $site->trackedKeywords()->count());
        $this->assertSame(2, $site->trackedKeywords()->where('tier', 'paused')->count());
        $this->assertSame(2, $site->trackedKeywords()->distinct()->count('market'));
        foreach (['daily', 'weekly', 'monthly'] as $tier) {
            $this->assertTrue($site->trackedKeywords()->where('tier', $tier)->exists());
        }
        $this->assertTrue($site->trackedKeywords()->whereNull('last_position')->exists());
        $this->assertSame(3, SerpSnapshot::query()->where('target_matched', false)->count());
        $this->assertTrue(SerpSnapshot::query()->where('has_ai_overview', true)->exists());
        $this->assertTrue(SerpSnapshot::query()->where('has_ai_overview', false)->exists());
        $this->assertDatabaseCount('tracked_keyword_daily', 540);
        $this->assertNotNull($site->seoBrief);
        $this->assertSame(1, SearchEngineUpdate::query()->whereNull('ended_at')->count());
        $this->assertDatabaseCount('search_engine_updates', 2);
        foreach (['url_index_states', 'url_crux_snapshots', 'url_backlink_snapshots'] as $table) {
            $this->assertDatabaseCount($table, 12);
        }
        foreach (Site::query()->get() as $demoSite) {
            $history = app(SiteKpiHistoryService::class)->history($demoSite, 90, [
                'gsc.clicks_28d', 'ga4.users_28d', 'ga4.engagement_rate_28d',
                'adsense.earnings_28d', 'amazon.earnings_*d',
            ]);
            $this->assertCount(5, $history['series']);
            foreach ($history['series'] as $series) {
                $this->assertCount(90, $series['points']);
                if (in_array($series['metric'], ['clicks_28d', 'users_28d'], true)) {
                    foreach ($series['points'] as $point) {
                        $this->assertEquals(floor($point['value']), $point['value'], 'Counting metrics must be whole numbers.');
                    }
                }
                $this->assertSame(today()->subDays(89)->toDateString(), $series['points'][0]['date']);
                $this->assertSame(today()->toDateString(), $series['points'][89]['date']);
                $this->assertNotSame($series['points'][0]['value'], $series['points'][89]['value']);
            }
        }
        foreach (SearchEngineUpdate::query()->get() as $update) {
            $this->assertTrue($update->started_at->between(today()->subDays(89), now()));
        }
        $snapshot = KpiSnapshot::query()->firstOrFail();
        $value = $snapshot->value;
        $this->assertDatabaseCount('kpi_snapshots', 4 * 5 * 90);
        $this->seed(DemoSeeder::class);
        $this->assertDatabaseCount('tracked_keywords', 60);
        $this->assertDatabaseCount('serp_snapshots', 60);
        $this->assertDatabaseCount('kpi_snapshots', 4 * 5 * 90);
        $this->assertSame($value, $snapshot->fresh()->value);
    }
}
