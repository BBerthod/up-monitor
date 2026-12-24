<?php

namespace Tests\Feature\Security;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Enums\KpiSource;
use App\Models\Insight;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\Site;
use App\Models\Team;
use App\Services\HealthDropDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Two teams declare a site on the same host. HEALTH_DROP insights used to be
 * purged and deduplicated by the hostname alone, outside any team scope: one
 * team's run deleted the other's open insight, and an open insight of one team
 * stopped the other from ever getting its own.
 */
class HealthDropTeamIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Monitor $monitorA;

    private Monitor $monitorB;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['monitorA', 'monitorB'] as $property) {
            $team = Team::factory()->create();
            $site = Site::factory()->for($team)->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
            $this->{$property} = Monitor::factory()->for($team)->create(['site_id' => $site->id, 'url' => 'https://example.com']);
        }
    }

    private function healthScores(Monitor $monitor, float $previous, float $current): void
    {
        foreach ([[$previous, now()->subDays(2)], [$current, now()->subDay()]] as [$value, $at]) {
            KpiSnapshot::factory()->create([
                'site' => 'example.com',
                'site_id' => $monitor->site_id,
                'source' => KpiSource::CUSTOM->value,
                'metric' => 'health_score',
                'value' => $value,
                'period_days' => 1,
                'captured_at' => $at,
                'meta' => ['grade' => $value >= 90 ? 'A' : 'F'],
            ]);
        }
    }

    private function openInsightFor(Monitor $monitor): Insight
    {
        return Insight::create([
            'team_id' => $monitor->team_id,
            'site' => 'example.com',
            'site_id' => $monitor->site_id,
            'monitor_id' => $monitor->id,
            'type' => InsightType::HEALTH_DROP,
            'severity' => InsightSeverity::CRITICAL,
            'title' => 'Health grade dropped: A -> F (score 95 -> 40)',
            'payload' => [],
            'impact_score' => 55,
            'detected_at' => now()->subDay(),
        ]);
    }

    public function test_a_run_for_one_team_does_not_purge_the_open_insight_of_the_other(): void
    {
        $insightA = $this->openInsightFor($this->monitorA);
        $this->healthScores($this->monitorB, 95, 96);

        $this->assertSame(0, app(HealthDropDetector::class)->detectForMonitor($this->monitorB));

        $this->assertDatabaseHas('insights', ['id' => $insightA->id]);
    }

    public function test_an_open_insight_of_one_team_does_not_stop_the_other_from_getting_its_own(): void
    {
        $this->openInsightFor($this->monitorA);
        $this->healthScores($this->monitorB, 95, 40);

        $this->assertSame(1, app(HealthDropDetector::class)->detectForMonitor($this->monitorB));

        $this->assertDatabaseHas('insights', [
            'type' => InsightType::HEALTH_DROP->value,
            'team_id' => $this->monitorB->team_id,
            'site_id' => $this->monitorB->site_id,
        ]);
        $this->assertSame(2, Insight::withoutGlobalScopes()->where('type', InsightType::HEALTH_DROP->value)->count());
    }

    public function test_a_monitor_without_a_site_does_not_purge_the_insight_of_a_site_of_its_team(): void
    {
        $insightA = $this->openInsightFor($this->monitorA);
        $orphan = Monitor::factory()->create(['team_id' => $this->monitorA->team_id, 'site_id' => null, 'url' => 'https://example.com/shop']);
        $this->healthScores($orphan, 95, 96);

        $this->assertSame(0, app(HealthDropDetector::class)->detectForMonitor($orphan));

        $this->assertDatabaseHas('insights', ['id' => $insightA->id]);
    }
}
