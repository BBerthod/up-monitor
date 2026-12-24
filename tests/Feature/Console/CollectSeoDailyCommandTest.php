<?php

namespace Tests\Feature\Console;

use App\Models\Site;
use App\Services\SeoDailyCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class CollectSeoDailyCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_collects_every_active_site_and_prints_one_line_each(): void
    {
        $active = Site::factory()->create(['is_active' => true]);
        $other = Site::factory()->create(['is_active' => true]);
        Site::factory()->create(['is_active' => false]);

        $this->mock(SeoDailyCollector::class, function (MockInterface $mock) use ($active, $other): void {
            $mock->shouldReceive('collect')->once()->withArgs(fn (Site $s, $days) => $s->id === $active->id && $days === null)->andReturn(['google' => 3, 'bing' => 1]);
            $mock->shouldReceive('collect')->once()->withArgs(fn (Site $s, $days) => $s->id === $other->id && $days === null)->andReturn(['google' => 0, 'bing' => 0]);
        });

        $this->artisan('seo:collect-daily')
            ->expectsOutputToContain("site {$active->id}: google 3 days, bing 1 days")
            ->expectsOutputToContain("site {$other->id}: google 0 days, bing 0 days")
            ->assertExitCode(0);
    }

    public function test_site_and_days_options_target_one_site_with_a_forced_window(): void
    {
        $site = Site::factory()->create(['is_active' => false]);
        Site::factory()->create();

        $this->mock(SeoDailyCollector::class, function (MockInterface $mock) use ($site): void {
            $mock->shouldReceive('collect')->once()->withArgs(fn (Site $s, $days) => $s->id === $site->id && $days === 60)->andReturn(['google' => 60, 'bing' => 0]);
        });

        $this->artisan('seo:collect-daily', ['--site' => $site->id, '--days' => 60])
            ->expectsOutputToContain("site {$site->id}: google 60 days")
            ->assertExitCode(0);
    }

    public function test_unknown_site_and_invalid_days_fail(): void
    {
        $this->artisan('seo:collect-daily', ['--site' => 999999])->assertExitCode(1);
        $this->artisan('seo:collect-daily', ['--days' => 'abc'])->assertExitCode(1);
    }
}
