<?php

namespace Tests\Feature\Services\Serp;

use App\Models\SerpResult;
use App\Models\SerpSnapshot;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\Serp\SerpCompetitorReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SerpCompetitorReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    public function test_aggregates_best_domain_positions_per_keyword_and_sorts_in_one_read_only_query(): void
    {
        $site = Site::factory()->create();
        foreach ([1, 2, 3] as $index) {
            $snapshot = SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($site))->create();
            $this->serpResult($snapshot, 'frequent.com', $index + 4);
            $this->serpResult($snapshot, 'ours.com', 1, ['is_ours' => true]);
            $this->serpResult($snapshot, 'not-organic.com', 1, ['type' => 'featured_snippet']);
            $this->serpResult($snapshot, 'too-low.com', 11);
            if ($index <= 2) {
                $this->serpResult($snapshot, 'better.com', $index);
                $this->serpResult($snapshot, 'better.com', 9);
                $this->serpResult($snapshot, 'worse.com', $index + 2);
            }
            if ($index === 1) {
                $this->serpResult($snapshot, 'single.com', 1);
                $this->serpResult($snapshot, 'single.com', 2);
            }
        }
        DB::enableQueryLog();
        DB::flushQueryLog();

        $report = app(SerpCompetitorReport::class)->forSite($site);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
        $this->assertStringStartsWith('select', $queries[0]['query']);
        $this->assertSame([
            ['domain' => 'frequent.com', 'keywords' => 3, 'avg_position' => 6.0, 'best_position' => 5],
            ['domain' => 'better.com', 'keywords' => 2, 'avg_position' => 1.5, 'best_position' => 1],
            ['domain' => 'worse.com', 'keywords' => 2, 'avg_position' => 3.5, 'best_position' => 3],
        ], $report);
        $this->assertSame(array_slice($report, 0, 2), app(SerpCompetitorReport::class)->forSite($site, limit: 2));
    }

    public function test_only_latest_active_site_snapshots_in_the_window_count_and_rounds_averages(): void
    {
        $site = Site::factory()->create();
        $other = Site::factory()->create();
        foreach ([1, 2, 2] as $rank) {
            $keyword = TrackedKeyword::factory()->for($site)->create();
            $old = SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDay()]);
            $this->serpResult($old, 'superseded.com', 1);
            $latest = SerpSnapshot::factory()->for($keyword)->create();
            $this->serpResult($latest, 'current.com', $rank);
        }
        foreach ([
            [$site, false, now()],
            [$site, true, now()->subDays(29)],
            [$other, true, now()],
        ] as [$owner, $active, $checkedAt]) {
            for ($i = 0; $i < 2; $i++) {
                $snapshot = SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($owner)->state(['active' => $active]))->create(['checked_at' => $checkedAt]);
                $this->serpResult($snapshot, 'excluded.com', 1);
            }
        }

        $report = app(SerpCompetitorReport::class)->forSite($site);
        $this->assertSame([
            ['domain' => 'current.com', 'keywords' => 3, 'avg_position' => 1.7, 'best_position' => 1],
        ], $report);
        $this->assertCount(2, app(SerpCompetitorReport::class)->forSite($site, days: 30));
    }

    public function test_window_boundary_and_equal_timestamp_snapshots_do_not_duplicate_keywords(): void
    {
        $site = Site::factory()->create();
        foreach ([1, 2] as $index) {
            $keyword = TrackedKeyword::factory()->for($site)->create();
            foreach (['superseded.com', 'latest.com'] as $domain) {
                $snapshot = SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDays(28)]);
                $this->serpResult($snapshot, $domain, 10);
            }
        }

        $this->assertSame([
            ['domain' => 'latest.com', 'keywords' => 2, 'avg_position' => 10.0, 'best_position' => 10],
        ], app(SerpCompetitorReport::class)->forSite($site));
        $this->assertSame([], app(SerpCompetitorReport::class)->forSite($site, days: 27));
    }

    private function serpResult(SerpSnapshot $snapshot, string $domain, int $rank, array $attributes = []): void
    {
        SerpResult::factory()->for($snapshot, 'snapshot')->create(array_merge([
            'domain' => $domain, 'rank_group' => $rank, 'rank_absolute' => $rank + 3,
        ], $attributes));
    }
}
