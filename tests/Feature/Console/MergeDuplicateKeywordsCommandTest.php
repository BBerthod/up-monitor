<?php

namespace Tests\Feature\Console;

use App\Models\Site;
use App\Models\TrackedKeyword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MergeDuplicateKeywordsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_keeps_the_best_keyword_and_deactivates_the_others_without_deleting(): void
    {
        $site = Site::factory()->create();
        $gsc = TrackedKeyword::factory()->for($site)->create(['keyword' => 'enigme difficile adulte', 'source' => 'gsc', 'gsc_impressions_28d' => 900]);
        $manual = TrackedKeyword::factory()->for($site)->create(['keyword' => 'énigme difficile adulte', 'source' => 'manual', 'gsc_impressions_28d' => 10]);
        $other = TrackedKeyword::factory()->for($site)->create(['keyword' => 'autre', 'source' => 'gsc']);
        $otherMarket = TrackedKeyword::factory()->for($site)->create(['keyword' => 'Énigme Difficile Adulte', 'market' => 'fr', 'source' => 'gsc']);

        $this->artisan('keywords:merge-duplicates')
            ->expectsOutput("{$site->id}\ten\t{$manual->id}\t{$gsc->id}\t{$manual->keyword}\t{$gsc->keyword}")
            ->assertSuccessful();

        $this->assertFalse($gsc->fresh()->active);
        $this->assertTrue($manual->fresh()->active);
        $this->assertTrue($other->fresh()->active);
        $this->assertTrue($otherMarket->fresh()->active);
        $this->assertDatabaseCount('tracked_keywords', 4);
    }

    public function test_target_wins_then_impressions_then_lowest_id_and_dry_run_writes_nothing(): void
    {
        $site = Site::factory()->create();
        $first = TrackedKeyword::factory()->for($site)->create(['keyword' => 'a b', 'source' => 'gsc']);
        $target = TrackedKeyword::factory()->for($site)->create(['keyword' => 'a-b', 'source' => 'gsc', 'is_target' => true]);

        $this->artisan('keywords:merge-duplicates', ['--dry-run' => true])
            ->expectsOutput("{$site->id}\ten\t{$target->id}\t{$first->id}\t{$target->keyword}\t{$first->keyword}")
            ->assertSuccessful();
        $this->assertTrue($first->fresh()->active);

        $this->artisan('keywords:merge-duplicates')->assertSuccessful();
        $this->assertFalse($first->fresh()->active);
        $this->assertTrue($target->fresh()->active);
    }
}
