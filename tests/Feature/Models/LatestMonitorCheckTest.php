<?php

namespace Tests\Feature\Models;

use App\Enums\CheckStatus;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LatestMonitorCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_the_latest_check_of_each_requested_monitor(): void
    {
        [$live, $paused, $unchecked, $other] = Monitor::factory()->count(4)->create()->all();

        MonitorCheck::factory()->down()->create(['monitor_id' => $live->id, 'checked_at' => now()->subHour()]);
        $liveLatest = MonitorCheck::factory()->create(['monitor_id' => $live->id, 'checked_at' => now(), 'response_time_ms' => 321]);
        MonitorCheck::factory()->create(['monitor_id' => $paused->id, 'checked_at' => now()->subDays(61)]);
        $pausedLatest = MonitorCheck::factory()->down()->create(['monitor_id' => $paused->id, 'checked_at' => now()->subDays(60)]);
        MonitorCheck::factory()->create(['monitor_id' => $other->id]);

        $latest = MonitorCheck::latestByMonitor([$live->id, $paused->id, $unchecked->id]);

        $this->assertEqualsCanonicalizing([$live->id, $paused->id], $latest->keys()->all());
        $this->assertSame($liveLatest->id, $latest[$live->id]->id);
        $this->assertSame(CheckStatus::UP, $latest[$live->id]->status);
        $this->assertSame(321, $latest[$live->id]->response_time_ms);
        $this->assertSame($pausedLatest->id, $latest[$paused->id]->id);
        $this->assertSame(CheckStatus::DOWN, $latest[$paused->id]->status);
    }

    public function test_two_checks_in_the_same_second_give_the_last_inserted(): void
    {
        $monitor = Monitor::factory()->create();
        $at = now()->startOfSecond();
        MonitorCheck::factory()->create(['monitor_id' => $monitor->id, 'checked_at' => $at]);
        $last = MonitorCheck::factory()->down()->create(['monitor_id' => $monitor->id, 'checked_at' => $at]);

        $this->assertSame($last->id, MonitorCheck::latestByMonitor(collect([$monitor->id]))[$monitor->id]->id);
    }

    public function test_an_empty_list_runs_no_query(): void
    {
        DB::enableQueryLog();

        $this->assertTrue(MonitorCheck::latestByMonitor([])->isEmpty());
        $this->assertSame([], DB::getQueryLog());
    }
}
