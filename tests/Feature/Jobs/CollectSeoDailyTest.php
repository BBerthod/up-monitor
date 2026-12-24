<?php

namespace Tests\Feature\Jobs;

use App\Jobs\CollectSeoDaily;
use App\Models\SeoDaily;
use App\Models\Site;
use App\Models\SiteMilestone;
use App\Services\Keywords\KeywordRevenueAttributor;
use App\Services\Keywords\TrackedKeywordDailyCollector;
use App\Services\MilestoneImpactService;
use App\Services\Seo\AiReferralCollector;
use App\Services\Seo\PageRevenueCollector;
use App\Services\SeoDailyCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class CollectSeoDailyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-11 10:00:00');

        // The collection itself is covered elsewhere: here it only reports what it wrote.
        $this->mock(SeoDailyCollector::class, function (MockInterface $mock): void {
            $mock->shouldReceive('collect')->andReturn(['google' => 3, 'bing' => 0]);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** A site with a confirmed milestone older than 35 days and a series that gives it a clear effect. */
    private function siteWithMeasurableMilestone(): array
    {
        $site = Site::factory()->create();
        $milestone = SiteMilestone::factory()->forSite($site)->create(['occurred_on' => '2026-09-01']);

        $rows = [];
        foreach (['2026-08-04' => 10, '2026-09-08' => 15] as $start => $clicks) {
            for ($i = 0; $i < 28; $i++) {
                $rows[] = [
                    'site_id' => $site->id, 'engine' => 'google', 'day' => Carbon::parse($start)->addDays($i)->toDateString(),
                    'clicks' => $clicks, 'impressions' => 100, 'ctr' => 0.1, 'position' => 10,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }
        SeoDaily::insert($rows);

        return [$site, $milestone];
    }

    public function test_it_measures_the_milestones_of_the_site_after_the_collection(): void
    {
        [$site, $milestone] = $this->siteWithMeasurableMilestone();
        [, $otherMilestone] = $this->siteWithMeasurableMilestone();

        app()->call([new CollectSeoDaily($site), 'handle']);

        $fresh = $milestone->fresh();
        $this->assertNotNull($fresh->impact_computed_at);
        $this->assertSame(50.0, $fresh->impact_delta_pct);
        // Another site's milestone is left for its own job.
        $this->assertNull($otherMilestone->fresh()->impact_computed_at);
    }

    public function test_the_log_reports_how_many_milestones_were_measured(): void
    {
        Log::spy();
        [$site] = $this->siteWithMeasurableMilestone();

        app()->call([new CollectSeoDaily($site), 'handle']);

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $message === 'CollectSeoDaily: completed'
            && $context['google_days'] === 3
            && $context['milestones_measured'] === 1)->once();
    }

    public function test_a_failing_measure_does_not_fail_the_job(): void
    {
        Log::spy();
        [$site, $milestone] = $this->siteWithMeasurableMilestone();

        $this->mock(MilestoneImpactService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('refreshAll')->once()->andThrow(new RuntimeException('boom'));
        });

        app()->call([new CollectSeoDaily($site), 'handle']);

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'CollectSeoDaily: milestone measure failed'
            && $context['site_id'] === $site->id
            && $context['error'] === 'boom')->once();
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $context['milestones_measured'] === 0)->once();
        $this->assertNull($milestone->fresh()->impact_computed_at);
    }

    public function test_it_reads_only_the_daily_series_and_leaves_the_details_to_their_own_job(): void
    {
        // The heavy reads overran the 180 s budget and took the series down with them.
        [$site, $milestone] = $this->siteWithMeasurableMilestone();
        $this->mock(TrackedKeywordDailyCollector::class, fn (MockInterface $mock) => $mock->shouldNotReceive('collect'));
        $this->mock(AiReferralCollector::class, fn (MockInterface $mock) => $mock->shouldNotReceive('collect'));
        $this->mock(PageRevenueCollector::class, fn (MockInterface $mock) => $mock->shouldNotReceive('collect'));
        $this->mock(KeywordRevenueAttributor::class, fn (MockInterface $mock) => $mock->shouldNotReceive('attribute'));

        app()->call([new CollectSeoDaily($site), 'handle']);

        $this->assertNotNull($milestone->fresh()->impact_computed_at);
    }
}
