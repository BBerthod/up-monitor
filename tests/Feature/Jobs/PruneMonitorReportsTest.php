<?php

namespace Tests\Feature\Jobs;

use App\Jobs\PruneMonitorReports;
use App\Models\MonitorReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PruneMonitorReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_deletes_reports_beyond_retention_and_keeps_the_rest(): void
    {
        config(['monitoring.monitor_reports.retention_days' => 400]);

        $old = MonitorReport::factory()->create(['run_at' => now()->subDays(401)]);
        $recent = MonitorReport::factory()->create(['run_at' => now()->subDays(399)]);

        (new PruneMonitorReports)->handle();

        $this->assertDatabaseMissing('monitor_reports', ['id' => $old->id]);
        $this->assertDatabaseHas('monitor_reports', ['id' => $recent->id]);
    }

    public function test_retention_below_one_day_deletes_nothing_and_warns(): void
    {
        Log::spy();
        $old = MonitorReport::factory()->create(['run_at' => now()->subDays(900)]);

        foreach ([0, -5] as $days) {
            config(['monitoring.monitor_reports.retention_days' => $days]);
            (new PruneMonitorReports)->handle();
        }

        $this->assertDatabaseHas('monitor_reports', ['id' => $old->id]);
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_honours_configured_retention(): void
    {
        config(['monitoring.monitor_reports.retention_days' => 30]);

        $old = MonitorReport::factory()->create(['run_at' => now()->subDays(31)]);
        $recent = MonitorReport::factory()->create(['run_at' => now()->subDays(29)]);

        (new PruneMonitorReports)->handle();

        $this->assertDatabaseMissing('monitor_reports', ['id' => $old->id]);
        $this->assertDatabaseHas('monitor_reports', ['id' => $recent->id]);
    }
}
