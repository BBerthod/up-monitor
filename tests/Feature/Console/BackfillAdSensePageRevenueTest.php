<?php

namespace Tests\Feature\Console;

use App\Models\Site;
use App\Services\AdSenseCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class BackfillAdSensePageRevenueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();

    }

    public function test_default_backfill_reads_thirty_complete_days_for_active_sites(): void
    {
        $this->freezeSecond();
        $site = Site::factory()->create();
        Site::factory()->create(['is_active' => false]);
        $this->mock(AdSenseCollector::class, function (MockInterface $mock) use ($site): void {
            $mock->shouldReceive('collectPageRevenue')->once()->withArgs(fn (Site $candidate, $from, $to) => $candidate->id === $site->id
                && $from->toDateTimeString() === now()->subDays(30)->startOfDay()->toDateTimeString()
                && $to->toDateTimeString() === now()->subDay()->startOfDay()->toDateTimeString())->andReturn(5);
        });

        $this->artisan('adsense:backfill-page-revenue')
            ->expectsOutputToContain("site {$site->id}: 5 page/day rows")
            ->assertExitCode(0);
    }

    public function test_site_option_can_target_an_inactive_site_and_override_the_window(): void
    {
        $this->freezeSecond();
        $site = Site::factory()->create(['is_active' => false]);
        Site::factory()->create();
        $this->mock(AdSenseCollector::class, function (MockInterface $mock) use ($site): void {
            $mock->shouldReceive('collectPageRevenue')->once()->withArgs(fn (Site $candidate, $from, $to) => $candidate->id === $site->id
                && $from->toDateString() === now()->subDays(30)->toDateString()
                && $to->toDateString() === now()->subDay()->toDateString())->andReturn(1);
        });

        $this->artisan('adsense:backfill-page-revenue', ['--site' => $site->id, '--days' => 30])->assertExitCode(0);
    }

    public function test_all_sites_reuse_the_window_even_if_the_date_changes_during_collection(): void
    {
        Site::factory()->count(2)->create();
        $from = now()->subDays(30)->toDateString();
        $to = now()->subDay()->toDateString();
        $this->mock(AdSenseCollector::class, function (MockInterface $mock) use ($from, $to): void {
            $mock->shouldReceive('collectPageRevenue')->twice()->withArgs(fn (Site $site, $start, $end) => $start->toDateString() === $from && $end->toDateString() === $to)
                ->andReturnUsing(function () {
                    $this->travel(1)->days();

                    return 0;
                });
        });

        $this->artisan('adsense:backfill-page-revenue')->assertExitCode(0);
    }

    public function test_invalid_options_and_unknown_sites_fail(): void
    {
        $this->mock(AdSenseCollector::class, fn (MockInterface $mock) => $mock->shouldNotReceive('collectPageRevenue'));
        foreach (['0', '-1', '31', 'abc'] as $days) {
            $this->artisan('adsense:backfill-page-revenue', ['--days' => $days])->assertExitCode(1);
        }
        $this->artisan('adsense:backfill-page-revenue', ['--site' => 'abc'])->assertExitCode(1);
        $this->artisan('adsense:backfill-page-revenue', ['--site' => 999999])->assertExitCode(1);
    }

    public function test_one_failure_does_not_stop_the_other_sites(): void
    {
        $this->freezeSecond();
        $first = Site::factory()->create();
        $second = Site::factory()->create();
        $this->mock(AdSenseCollector::class, function (MockInterface $mock) use ($first, $second): void {
            $mock->shouldReceive('collectPageRevenue')->once()->withArgs(fn (Site $site, $from, $to) => $site->id === $first->id)
                ->andThrow(new RuntimeException('GA4 unavailable'));
            $mock->shouldReceive('collectPageRevenue')->once()->withArgs(fn (Site $site, $from, $to) => $site->id === $second->id)->andReturn(2);
        });

        $this->artisan('adsense:backfill-page-revenue')
            ->expectsOutputToContain("site {$second->id}: 2 page/day rows")
            ->assertExitCode(1);
    }
}
