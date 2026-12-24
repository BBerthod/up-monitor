<?php

namespace Tests\Feature\Security;

use App\Enums\KpiRegressionSeverity;
use App\Enums\KpiSource;
use App\Models\BusinessKpiIncident;
use App\Models\Site;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * business_kpi_incidents.site_id is nullOnDelete: an incident left open when its
 * site is deleted would keep its team, lose its site and stay open for good,
 * readable by nobody. The site closes its open incidents before it goes.
 */
class SiteDeletionKpiIncidentsTest extends TestCase
{
    use RefreshDatabase;

    private function incident(Site $site, string $metric, ?string $resolvedAt = null): BusinessKpiIncident
    {
        return BusinessKpiIncident::create([
            'site' => 'example.com',
            'site_id' => $site->id,
            'team_id' => $site->team_id,
            'source' => KpiSource::GSC->value,
            'metric' => $metric,
            'severity' => KpiRegressionSeverity::MAJOR->value,
            'baseline_value' => 1000,
            'current_value' => 500,
            'delta_pct' => -50,
            'detected_at' => now()->subDays(3),
            'resolved_at' => $resolvedAt,
        ]);
    }

    public function test_deleting_a_site_closes_its_open_kpi_incidents_only(): void
    {
        $this->travelTo(now()->startOfSecond());

        $team = Team::factory()->create();
        $site = Site::factory()->create(['team_id' => $team->id]);
        $otherSite = Site::factory()->create(['team_id' => $team->id]);

        $open = $this->incident($site, 'clicks_28d');
        $resolvedAt = now()->subDay();
        $closed = $this->incident($site, 'impressions_28d', $resolvedAt->toDateTimeString());
        $foreign = $this->incident($otherSite, 'clicks_28d');

        $site->delete();

        $this->assertNotNull($open->fresh()->resolved_at);
        $this->assertTrue($open->fresh()->resolved_at->equalTo(now()));
        $this->assertTrue($closed->fresh()->resolved_at->equalTo($resolvedAt));
        $this->assertNull($foreign->fresh()->resolved_at);
        $this->assertSame($otherSite->id, $foreign->fresh()->site_id);
    }
}
