<?php

namespace Tests\Feature\Services\Serp;

use App\Models\SerpSnapshot;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\Serp\AiOverviewPresenceReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AiOverviewPresenceReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    public function test_counts_all_window_snapshots_but_lists_only_latest_ai_overviews_without_writes(): void
    {
        $site = Site::factory()->create();
        $first = TrackedKeyword::factory()->for($site)->create(['keyword' => 'alpha', 'market' => 'fr']);
        $second = TrackedKeyword::factory()->for($site)->create(['keyword' => 'beta', 'market' => 'en']);
        $third = TrackedKeyword::factory()->for($site)->create(['keyword' => 'gamma']);
        SerpSnapshot::factory()->for($first)->create(['checked_at' => now()->subDay(), 'has_ai_overview' => true, 'ai_overview_cites_us' => false]);
        $latest = SerpSnapshot::factory()->for($first)->create(['has_ai_overview' => true, 'ai_overview_cites_us' => true]);
        SerpSnapshot::factory()->for($second)->create(['has_ai_overview' => true, 'ai_overview_cites_us' => null]);
        SerpSnapshot::factory()->for($third)->create(['checked_at' => now()->subDay(), 'has_ai_overview' => true, 'ai_overview_cites_us' => true]);
        SerpSnapshot::factory()->for($third)->create(['has_ai_overview' => false]);
        SerpSnapshot::factory()->for($first)->create(['checked_at' => now()->subDays(29), 'has_ai_overview' => true, 'ai_overview_cites_us' => true]);
        SerpSnapshot::factory()->create(['has_ai_overview' => true, 'ai_overview_cites_us' => true]);
        $before = $latest->fresh()->getAttributes();
        DB::enableQueryLog();
        DB::flushQueryLog();

        $report = app(AiOverviewPresenceReport::class)->forSite($site);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(3, $queries);
        foreach ($queries as $query) {
            $this->assertStringStartsWith('select', $query['query']);
        }
        $this->assertSame([
            'snapshots' => 5, 'with_ai_overview' => 4, 'citing_us' => 2, 'share_citing' => 0.5,
            'keywords' => [
                ['keyword' => 'alpha', 'market' => 'fr', 'cites_us' => true],
                ['keyword' => 'beta', 'market' => 'en', 'cites_us' => null],
            ],
        ], $report);
        $this->assertSame($before, $latest->fresh()->getAttributes());
    }

    public function test_share_is_null_for_empty_sites_and_windows_without_ai_overviews(): void
    {
        $site = Site::factory()->create();
        $service = app(AiOverviewPresenceReport::class);
        $this->assertSame([
            'snapshots' => 0, 'with_ai_overview' => 0, 'citing_us' => 0, 'share_citing' => null, 'keywords' => [],
        ], $service->forSite($site));
        SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($site))->create();
        $this->assertSame([
            'snapshots' => 1, 'with_ai_overview' => 0, 'citing_us' => 0, 'share_citing' => null, 'keywords' => [],
        ], $service->forSite($site));
    }

    public function test_rounds_the_share_and_applies_the_window_to_counts_and_latest_keywords(): void
    {
        $site = Site::factory()->create();
        foreach ([true, false, null] as $cites) {
            SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($site))->create([
                'checked_at' => now()->subDays(28), 'has_ai_overview' => true, 'ai_overview_cites_us' => $cites,
            ]);
        }
        $report = app(AiOverviewPresenceReport::class)->forSite($site);
        $this->assertSame(0.333, $report['share_citing']);
        $this->assertCount(3, $report['keywords']);
        $this->assertSame([
            'snapshots' => 0, 'with_ai_overview' => 0, 'citing_us' => 0, 'share_citing' => null, 'keywords' => [],
        ], app(AiOverviewPresenceReport::class)->forSite($site, days: 27));
    }
}
