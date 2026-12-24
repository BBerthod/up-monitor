<?php

namespace Tests\Feature\Services;

use App\Enums\IncidentCause;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Team;
use App\Services\WeeklyReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WeeklyReportServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_counts_overlap_for_an_incident_that_started_before_the_window(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['name' => 'Example']);

        MonitorIncident::factory()->create([
            'monitor_id' => $monitor->id,
            'cause' => IncidentCause::TIMEOUT,
            'started_at' => Carbon::parse('2026-11-01 12:00:00'),
            'resolved_at' => Carbon::parse('2026-11-04 12:00:00'),
        ]);

        $report = (new WeeklyReportService)->generate($team);

        $this->assertSame(1, $report['incident_count']);
        $this->assertSame(24 * 60, $report['total_downtime_minutes']);
    }

    public function test_counts_overlap_for_an_incident_still_open(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['name' => 'Example']);

        MonitorIncident::factory()->create([
            'monitor_id' => $monitor->id,
            'cause' => IncidentCause::TIMEOUT,
            'started_at' => Carbon::parse('2026-11-08 12:00:00'),
            'resolved_at' => null,
        ]);

        $report = (new WeeklyReportService)->generate($team);

        $this->assertSame(1, $report['incident_count']);
        $this->assertSame(2 * 24 * 60, $report['total_downtime_minutes']);
    }

    public function test_ignores_an_incident_that_ended_before_the_window(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['name' => 'Example']);

        MonitorIncident::factory()->create([
            'monitor_id' => $monitor->id,
            'cause' => IncidentCause::TIMEOUT,
            'started_at' => Carbon::parse('2026-10-30 12:00:00'),
            'resolved_at' => Carbon::parse('2026-11-02 12:00:00'),
        ]);

        $report = (new WeeklyReportService)->generate($team);

        $this->assertSame(0, $report['incident_count']);
        $this->assertSame(0, $report['total_downtime_minutes']);
    }
}
