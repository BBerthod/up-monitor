<?php

namespace Tests\Feature\Security;

use App\Enums\KpiRegressionSeverity;
use App\Enums\KpiSource;
use App\Models\BusinessKpiIncident;
use App\Models\KpiSnapshot;
use App\Models\Site;
use App\Models\Team;
use App\Services\KpiRegressionDetector;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Two teams watch the same host name. Business KPI incidents were keyed by host
 * name only, so the open incident of team A stopped team B from opening its own,
 * and the recovery of B's metric resolved A's incident. Each owner (a site, or the
 * team of a monitor without a site) now has its own incidents.
 */
class BusinessKpiIncidentSiteIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const METRIC = 'clicks_28d';

    private KpiRegressionDetector $detector;

    protected function setUp(): void
    {
        parent::setUp();

        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('notifyBusinessKpi')->andReturn(null);
        $this->app->instance(NotificationService::class, $notifications);

        $this->detector = app(KpiRegressionDetector::class);
    }

    private function snapshot(string $host, ?int $siteId, float $value, int $daysAgo = 0): KpiSnapshot
    {
        return KpiSnapshot::factory()->create([
            'site' => $host,
            'site_id' => $siteId,
            'source' => KpiSource::GSC->value,
            'metric' => self::METRIC,
            'value' => $value,
            'period_days' => 28,
            'captured_at' => now()->subDays($daysAgo),
        ]);
    }

    private function history(string $host, ?int $siteId): void
    {
        for ($day = 8; $day >= 1; $day--) {
            $this->snapshot($host, $siteId, 1000, $day);
        }
    }

    private function analyse(string $host, ?int $siteId, int $teamId, float $value): void
    {
        $this->detector->analyse($host, [$this->snapshot($host, $siteId, $value)], $teamId);
    }

    /**
     * @return Collection<int, BusinessKpiIncident>
     */
    private function open(): Collection
    {
        return BusinessKpiIncident::query()->whereNull('resolved_at')->orderBy('id')->get();
    }

    public function test_two_sites_on_one_host_each_open_and_resolve_their_own_incident(): void
    {
        $teamA = Team::factory()->create();
        $teamB = Team::factory()->create();
        $siteA = Site::factory()->for($teamA)->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
        $siteB = Site::factory()->for($teamB)->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
        $this->history('example.com', $siteA->id);
        $this->history('example.com', $siteB->id);

        $this->analyse('example.com', $siteA->id, $teamA->id, 700);
        $this->analyse('example.com', $siteB->id, $teamB->id, 700);

        $open = $this->open();
        $this->assertCount(2, $open, "A's open incident must not stop B from opening its own.");
        $this->assertSame([$siteA->id, $siteB->id], $open->pluck('site_id')->all());
        $this->assertSame([$teamA->id, $teamB->id], $open->pluck('team_id')->all());

        // B recovers: only B's incident is resolved.
        $this->analyse('example.com', $siteB->id, $teamB->id, 1000);

        $open = $this->open();
        $this->assertCount(1, $open);
        $this->assertSame($siteA->id, $open->first()->site_id);
        $this->assertNotNull(BusinessKpiIncident::query()->where('site_id', $siteB->id)->value('resolved_at'));
    }

    public function test_an_incident_of_a_monitor_without_a_site_is_carried_by_its_team(): void
    {
        $teamA = Team::factory()->create();
        $teamB = Team::factory()->create();
        $this->history('example.org', null);

        $this->analyse('example.org', null, $teamA->id, 700);

        $incidentA = BusinessKpiIncident::query()->sole();
        $this->assertNull($incidentA->site_id);
        $this->assertSame($teamA->id, $incidentA->team_id);

        // Team B, also monitoring example.org without a site, opens its own...
        $this->analyse('example.org', null, $teamB->id, 600);
        $this->assertSame([$teamA->id, $teamB->id], $this->open()->pluck('team_id')->all());

        // ...and its recovery leaves A's incident open.
        $this->analyse('example.org', null, $teamB->id, 1000);

        $this->assertSame([$teamA->id], $this->open()->pluck('team_id')->all());
        $this->assertNull($incidentA->fresh()->resolved_at);
    }

    public function test_a_site_never_reads_the_incident_of_a_monitor_without_a_site_on_its_host(): void
    {
        $teamA = Team::factory()->create();
        $siteA = Site::factory()->for($teamA)->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
        $orphanTeam = Team::factory()->create();
        $this->history('example.com', null);
        $this->history('example.com', $siteA->id);

        $this->analyse('example.com', null, $orphanTeam->id, 700);
        $this->analyse('example.com', $siteA->id, $teamA->id, 1000);

        $this->assertSame([$orphanTeam->id], $this->open()->pluck('team_id')->all());
    }

    public function test_an_unowned_open_incident_is_resolved_once_and_never_duplicated(): void
    {
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
        $this->history('example.com', $site->id);
        $legacy = BusinessKpiIncident::create([
            'site' => 'example.com',
            'source' => KpiSource::GSC->value,
            'metric' => self::METRIC,
            'severity' => KpiRegressionSeverity::MAJOR->value,
            'baseline_value' => 1000,
            'current_value' => 700,
            'delta_pct' => -30,
            'detected_at' => now()->subDays(3),
        ]);

        $this->analyse('example.com', $site->id, $team->id, 700);
        $this->analyse('example.com', $site->id, $team->id, 650);

        $this->assertNotNull($legacy->fresh()->resolved_at);
        $open = $this->open();
        $this->assertCount(1, $open);
        $this->assertSame($site->id, $open->first()->site_id);
        $this->assertSame($team->id, $open->first()->team_id);
    }
}
