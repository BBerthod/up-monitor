<?php

namespace Tests\Feature\Services\Serp;

use App\Models\SerpSnapshot;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Models\TrackedKeywordDaily;
use App\Services\Serp\SerpTrackingHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SerpTrackingHealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_weights_gsc_by_impressions_and_excludes_other_sites_stale_and_unobserved_keywords(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 8)->startOfDay()->addHours(12));
        $site = Site::factory()->create();
        $eligible = TrackedKeyword::factory()->for($site)->create();
        foreach ([[2, 100], [20, 1]] as [$position, $impressions]) {
            TrackedKeywordDaily::factory()->create(['tracked_keyword_id' => $eligible->id, 'day' => now()->subDays($impressions === 100 ? 1 : 2), 'position' => $position, 'impressions' => $impressions]);
        }
        foreach ([null, 3] as $position) {
            SerpSnapshot::factory()->create(['tracked_keyword_id' => $eligible->id, 'checked_at' => now()->subDay(), 'position' => $position]);
        }
        SerpSnapshot::factory()->create(['tracked_keyword_id' => $eligible->id, 'checked_at' => now()->subDays(8), 'position' => null]);
        SerpSnapshot::factory()->create(['tracked_keyword_id' => $eligible->id, 'checked_at' => now()->startOfDay(), 'position' => null]);
        foreach ([$site, Site::factory()->create()] as $otherSite) {
            $keyword = TrackedKeyword::factory()->for($otherSite)->create();
            TrackedKeywordDaily::factory()->create(['tracked_keyword_id' => $keyword->id, 'day' => now()->subDay(), 'position' => $otherSite->id === $site->id ? 20 : 2]);
            SerpSnapshot::factory()->create(['tracked_keyword_id' => $keyword->id, 'checked_at' => now()->subDay(), 'position' => null]);
        }
        $health = app(SerpTrackingHealth::class)->forSite($site);
        $this->assertSame(2, $health['eligible_snapshots']);
        $this->assertSame(1, $health['snapshots_without_position']);
        $this->assertSame(0.5, $health['share_without_position']);
        $this->assertNull(app(SerpTrackingHealth::class)->forSite(Site::factory()->create())['share_without_position']);
    }

    public function test_leaves_out_keywords_below_the_impression_minimum(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->startOfDay()->addHours(12));
        $site = Site::factory()->create();
        $generic = TrackedKeyword::factory()->for($site)->create();
        $busy = TrackedKeyword::factory()->for($site)->create();
        $inactive = TrackedKeyword::factory()->for($site)->create(['active' => false]);
        foreach ([[$generic, 19], [$busy, 20], [$inactive, 5]] as [$keyword, $impressions]) {
            TrackedKeywordDaily::factory()->create(['tracked_keyword_id' => $keyword->id, 'day' => now()->subDay(), 'position' => 4, 'impressions' => $impressions]);
            SerpSnapshot::factory()->create(['tracked_keyword_id' => $keyword->id, 'checked_at' => now()->subDay(), 'position' => null]);
        }
        SerpSnapshot::factory()->create(['tracked_keyword_id' => $busy->id, 'checked_at' => now()->subDays(2), 'position' => 5]);

        $health = app(SerpTrackingHealth::class)->forSite($site);
        $this->assertSame(20, $health['min_impressions']);
        $this->assertSame(1, $health['keywords_below_min_impressions']);
        $this->assertSame(2, $health['eligible_snapshots']);
        $this->assertSame(1, $health['snapshots_without_position']);

        $unfiltered = app(SerpTrackingHealth::class)->forSite($site, 0);
        $this->assertSame(0, $unfiltered['keywords_below_min_impressions']);
        $this->assertSame(3, $unfiltered['eligible_snapshots']);
        $this->assertSame(2, $unfiltered['snapshots_without_position']);
    }
}
