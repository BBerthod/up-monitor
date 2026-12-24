<?php

namespace Tests\Feature\Services;

use App\Enums\KpiRegressionSeverity;
use App\Models\BusinessKpiIncident;
use App\Models\KpiSnapshot;
use App\Services\KpiRegressionDetector;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

/**
 * Replays 14 days of real nightly TTFB through the regression detector, one
 * collection per day at 03:00 UTC as in production.
 *
 * Fixture: tests/Fixtures/ttfb_history_14d.json — daily ttfb_p50_ms and
 * ttfb_p95_ms of 15 production sites, 2026-11-15 to 2026-11-28, read from
 * the Up API (domains anonymised). Values range from 26 to 450 ms and swing
 * by more than 30 % from one night to the next with no outage behind them;
 * the 03:00 collection turned that into waves of "Business KPI" alerts
 * (21 alerts on 13 sites on 2026-11-28).
 */
class KpiTtfbHistoryReplayTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = 'tests/Fixtures/ttfb_history_14d.json';

    protected function setUp(): void
    {
        parent::setUp();

        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('notifyBusinessKpi')->andReturn(null);
        $this->app->instance(NotificationService::class, $notifications);
    }

    public function test_ordinary_variation_raises_no_alert_with_the_default_gates(): void
    {
        $this->assertSame(['minor' => 0, 'major' => 0], $this->replay($this->history()));
    }

    public function test_without_the_ms_floor_and_the_confirmation_the_same_history_is_noise(): void
    {
        config([
            'monitoring.kpi.ttfb_min_increase_ms.minor' => 0,
            'monitoring.kpi.ttfb_min_increase_ms.major' => 0,
            'monitoring.kpi.ttfb_confirmations' => 1,
        ]);

        $counts = $this->replay($this->history());

        // The gates, not the dropped p95, are what silence the p50 noise.
        $this->assertGreaterThan(0, $counts['minor'] + $counts['major']);
    }

    public function test_a_clear_regression_in_the_replay_still_raises_one_major_alert(): void
    {
        $history = $this->history();
        $dates = array_column(reset($history)['ttfb.ttfb_p50_ms'], 0);
        $last = count($dates) - 1;

        // 80 ms every night, then 600 ms on the last two collections.
        $points = static fn (float $before, float $after): array => array_map(
            static fn (string $date, int $i): array => [$date, $i >= $last - 1 ? $after : $before],
            $dates,
            array_keys($dates),
        );
        $history['regressed.example.com'] = [
            'ttfb.ttfb_p50_ms' => $points(80.0, 600.0),
            'ttfb.ttfb_p95_ms' => $points(95.0, 700.0),
        ];

        $this->assertSame(['minor' => 0, 'major' => 1], $this->replay($history));
        $this->assertDatabaseHas('business_kpi_incidents', [
            'site' => 'regressed.example.com',
            'metric' => 'ttfb_p50_ms',
            'severity' => KpiRegressionSeverity::MAJOR->value,
        ]);
    }

    /**
     * @return array<string, array<string, list<array{0: string, 1: float}>>>
     */
    private function history(): array
    {
        return json_decode(file_get_contents(base_path(self::FIXTURE)), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * One collection per day, in date order: each site gets its snapshots at
     * 03:00 UTC, then the detector runs on them, as DispatchKpiCollection does.
     *
     * @param  array<string, array<string, list<array{0: string, 1: float}>>>  $history
     * @return array{minor: int, major: int} Incidents opened, each one a notification.
     */
    private function replay(array $history): array
    {
        $collections = [];
        foreach ($history as $site => $series) {
            foreach ($series as $key => $points) {
                [$source, $metric] = explode('.', $key, 2);
                foreach ($points as [$date, $value]) {
                    $collections[$date][$site][] = [$source, $metric, (float) $value];
                }
            }
        }
        ksort($collections);

        $detector = app(KpiRegressionDetector::class);

        foreach ($collections as $date => $sites) {
            $this->travelTo(Carbon::parse("{$date} 03:00:00", 'UTC'));

            foreach ($sites as $site => $rows) {
                $snapshots = array_map(static fn (array $row): KpiSnapshot => KpiSnapshot::create([
                    'site' => $site,
                    'source' => $row[0],
                    'metric' => $row[1],
                    'value' => $row[2],
                    'period_days' => 1,
                    'captured_at' => now(),
                ]), $rows);

                $detector->analyse($site, $snapshots);
            }
        }

        $this->travelBack();

        return [
            'minor' => BusinessKpiIncident::where('severity', KpiRegressionSeverity::MINOR->value)->count(),
            'major' => BusinessKpiIncident::where('severity', KpiRegressionSeverity::MAJOR->value)->count(),
        ];
    }
}
