<?php

namespace Tests\Feature\Console;

use App\Models\Site;
use App\Services\Seo\AiReferralCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class BackfillAiReferralsTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_backfill_reads_ninety_complete_days_for_active_sites(): void
    {
        $this->freezeSecond();
        $site = Site::factory()->create();
        Site::factory()->create(['is_active' => false]);
        $this->mock(AiReferralCollector::class, function (MockInterface $mock) use ($site): void {
            $mock->shouldReceive('collect')->once()->withArgs(fn (Site $candidate, $from, $to) => $candidate->id === $site->id
                && $from->toDateTimeString() === now()->subDays(90)->startOfDay()->toDateTimeString()
                && $to->toDateTimeString() === now()->subDay()->startOfDay()->toDateTimeString())->andReturn(5);
        });

        $this->artisan('seo:backfill-ai-referrals')
            ->expectsOutputToContain("site {$site->id}: 5 source/day rows")
            ->assertExitCode(0);
    }

    public function test_site_option_can_target_an_inactive_site_and_override_the_window(): void
    {
        $this->freezeSecond();
        $site = Site::factory()->create(['is_active' => false]);
        Site::factory()->create();
        $this->mock(AiReferralCollector::class, function (MockInterface $mock) use ($site): void {
            $mock->shouldReceive('collect')->once()->withArgs(fn (Site $candidate, $from, $to) => $candidate->id === $site->id
                && $from->toDateString() === now()->subDays(30)->toDateString()
                && $to->toDateString() === now()->subDay()->toDateString())->andReturn(1);
        });

        $this->artisan('seo:backfill-ai-referrals', ['--site' => $site->id, '--days' => 30])->assertExitCode(0);
    }

    public function test_invalid_options_and_unknown_sites_fail(): void
    {
        $this->mock(AiReferralCollector::class, fn (MockInterface $mock) => $mock->shouldNotReceive('collect'));
        foreach (['0', '-1', '401', 'abc'] as $days) {
            $this->artisan('seo:backfill-ai-referrals', ['--days' => $days])->assertExitCode(1);
        }
        $this->artisan('seo:backfill-ai-referrals', ['--site' => 'abc'])->assertExitCode(1);
        $this->artisan('seo:backfill-ai-referrals', ['--site' => 999999])->assertExitCode(1);
    }

    public function test_one_failure_does_not_stop_the_other_sites(): void
    {
        $this->freezeSecond();
        $first = Site::factory()->create();
        $second = Site::factory()->create();
        $this->mock(AiReferralCollector::class, function (MockInterface $mock) use ($first, $second): void {
            $mock->shouldReceive('collect')->once()->withArgs(fn (Site $site, $from, $to) => $site->id === $first->id)
                ->andThrow(new RuntimeException('GA4 unavailable'));
            $mock->shouldReceive('collect')->once()->withArgs(fn (Site $site, $from, $to) => $site->id === $second->id)->andReturn(2);
        });

        $this->artisan('seo:backfill-ai-referrals')
            ->expectsOutputToContain("site {$second->id}: 2 source/day rows")
            ->assertExitCode(1);
    }
}
