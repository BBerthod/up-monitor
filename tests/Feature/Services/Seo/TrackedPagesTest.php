<?php

namespace Tests\Feature\Services\Seo;

use App\Models\SerpSnapshot;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\Seo\TrackedPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TrackedPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_union_is_normalized_deduplicated_and_filtered_by_tier(): void
    {
        $this->freezeSecond();
        $site = Site::factory()->create();
        $daily = TrackedKeyword::factory()->for($site)->create(['tier' => 'daily', 'target_url' => 'http://EXAMPLE.com/a#target']);
        TrackedKeyword::factory()->for($site)->create(['tier' => 'weekly', 'target_url' => 'https://example.com/a#duplicate']);
        TrackedKeyword::factory()->for($site)->create(['tier' => 'monthly', 'target_url' => 'https://EXAMPLE.com/monthly']);
        TrackedKeyword::factory()->for($site)->create(['target_url' => null]);
        foreach ([['tier' => 'paused'], ['active' => false, 'tier' => 'daily']] as $attributes) {
            $ignored = TrackedKeyword::factory()->for($site)->create($attributes + ['target_url' => 'https://example.com/ignored']);
            SerpSnapshot::factory()->for($ignored, 'trackedKeyword')->create(['our_url' => 'https://example.com/ignored-serp']);
        }
        SerpSnapshot::factory()->for($daily, 'trackedKeyword')->create(['our_url' => 'https://example.com/old', 'checked_at' => now()->subDay()]);
        SerpSnapshot::factory()->for($daily, 'trackedKeyword')->create(['our_url' => 'http://EXAMPLE.COM/b?q=1#serp']);
        $weekly = TrackedKeyword::factory()->for($site)->create(['tier' => 'weekly']);
        SerpSnapshot::factory()->for($weekly, 'trackedKeyword')->create(['our_url' => 'https://example.com/weekly-serp']);
        TrackedKeyword::factory()->create(['target_url' => 'https://foreign.com/']);

        $pages = app(TrackedPages::class);
        $this->assertSame(['https://example.com/a', 'https://example.com/b?q=1', 'https://example.com/monthly'], $pages->forSite($site)->all());
        $this->assertSame(['https://example.com/a', 'https://example.com/b?q=1'], $pages->forSite($site, 'daily')->all());
        $this->assertSame(['https://example.com/a'], $pages->forSite($site, 'weekly')->all());
        $this->assertSame([], $pages->forSite($site, 'paused')->all());
    }

    public function test_latest_snapshot_ties_are_deterministic_and_a_null_url_does_not_revive_old_results(): void
    {
        $this->freezeSecond();
        $site = Site::factory()->create();
        $keywords = TrackedKeyword::factory()->for($site)->count(10)->create(['tier' => 'daily']);
        foreach ($keywords as $keyword) {
            SerpSnapshot::factory()->for($keyword, 'trackedKeyword')->create(['our_url' => 'https://example.com/old']);
            SerpSnapshot::factory()->for($keyword, 'trackedKeyword')->create(['our_url' => null]);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame([], app(TrackedPages::class)->forSite($site)->all());
        $this->assertCount(2, DB::getQueryLog());
        DB::disableQueryLog();
    }
}
