<?php

namespace Tests\Feature\Services;

use App\Enums\IncidentCause;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Services\MonitorFlapDampener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MonitorFlapAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfSecond());
        Cache::flush();
        config(['monitoring.flapping.min_incidents' => 4, 'monitoring.flapping.stable_minutes' => 30]);
    }

    #[DataProvider('functionalIncidents')]
    public function test_functional_activity_does_not_block_stable_recovery_or_inflate_count(IncidentCause $cause, bool $open): void
    {
        $monitor = Monitor::factory()->create(['url' => 'http://example.com']);
        $availability = MonitorIncident::factory()->for($monitor)->create([
            'started_at' => now()->subMinutes(60),
            'resolved_at' => now()->subMinutes(40),
        ]);
        MonitorIncident::factory()->for($monitor)->create([
            'cause' => $cause,
            'started_at' => now()->subMinutes(5),
            'resolved_at' => $open ? null : now()->subMinute(),
        ]);
        $dampener = app(MonitorFlapDampener::class);
        $dampener->markMuted($monitor, $availability);

        $recovered = $dampener->recoverIfStable($monitor, true);

        $this->assertNotNull($recovered);
        $this->assertSame($availability->id, $recovered['incident']->id);
        $this->assertSame(1, $recovered['incident_count']);
        $this->assertFalse($dampener->shouldMute($monitor));
    }

    #[DataProvider('functionalIncidents')]
    public function test_sustained_outage_release_ignores_newer_functional_incident(IncidentCause $cause, bool $open): void
    {
        $monitor = Monitor::factory()->create(['url' => 'http://example.com']);
        $availability = MonitorIncident::factory()->for($monitor)->create(['started_at' => now()->subMinutes(45)]);
        MonitorIncident::factory()->for($monitor)->create([
            'cause' => $cause,
            'started_at' => now()->subMinutes(5),
            'resolved_at' => $open ? null : now()->subMinute(),
        ]);
        $dampener = app(MonitorFlapDampener::class);
        $dampener->markMuted($monitor, $availability);

        $released = $dampener->releaseIfSustainedOutage($monitor, false);

        $this->assertNotNull($released);
        $this->assertSame($availability->id, $released->id);
        $this->assertFalse($dampener->shouldMute($monitor));
    }

    public static function functionalIncidents(): array
    {
        return [
            'open functional' => [IncidentCause::FUNCTIONAL, true],
            'resolved functional' => [IncidentCause::FUNCTIONAL, false],
            'open business regression' => [IncidentCause::BUSINESS_REGRESSION, true],
            'resolved business regression' => [IncidentCause::BUSINESS_REGRESSION, false],
            'open smoke test' => [IncidentCause::FAILED_SMOKE_TEST, true],
            'resolved smoke test' => [IncidentCause::FAILED_SMOKE_TEST, false],
        ];
    }
}
