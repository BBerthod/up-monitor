<?php

namespace Tests\Feature\Console;

use App\Models\Site;
use App\Models\TrackedKeyword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClusterKeywordsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    public function test_pauses_members_keeps_targets_and_changes_nothing_else(): void
    {
        $site = Site::factory()->create();
        $pivot = TrackedKeyword::factory()->for($site)->create(['keyword' => 'enigme logique', 'is_target' => true, 'gsc_impressions_28d' => 50]);
        $target = TrackedKeyword::factory()->for($site)->create(['keyword' => 'énigmes logiques', 'is_target' => true]);
        $member = TrackedKeyword::factory()->for($site)->create(['keyword' => 'une enigme de logique', 'tier' => 'daily']);
        $alone = TrackedKeyword::factory()->for($site)->create(['keyword' => 'devinette']);

        $this->artisan('keywords:cluster', ['--site' => $site->id])
            ->expectsOutput("{$site->id}\ten\t{$pivot->id}\tenigme logique\t{$target->id}\ténigmes logiques\tlexical\t0\tprotected")
            ->expectsOutput("{$site->id}\ten\t{$pivot->id}\tenigme logique\t{$member->id}\tune enigme de logique\tlexical\t0\tpaused")
            ->expectsOutput("{$site->id}: 1 groups, 1 paused, 1 protected")
            ->assertSuccessful();

        $member->refresh();
        $this->assertSame('paused', $member->tier);
        $this->assertTrue($member->tier_changed_at->equalTo(now()));
        $this->assertTrue($member->active);
        $this->assertSame('une enigme de logique', $member->keyword);
        $this->assertSame('weekly', $target->fresh()->tier);
        $this->assertSame('weekly', $pivot->fresh()->tier);
        $this->assertSame('weekly', $alone->fresh()->tier);
    }

    public function test_keeps_a_member_whose_tier_is_locked_by_hand(): void
    {
        $site = Site::factory()->create();
        $pivot = TrackedKeyword::factory()->for($site)->create(['keyword' => 'riddle', 'is_target' => true]);
        $locked = TrackedKeyword::factory()->for($site)->create(['keyword' => 'riddles', 'tier' => 'daily', 'tier_locked' => true]);
        $member = TrackedKeyword::factory()->for($site)->create(['keyword' => 'the riddle', 'tier' => 'daily']);

        $this->artisan('keywords:cluster', ['--site' => $site->id])
            ->expectsOutput("{$site->id}: 1 groups, 1 paused, 1 protected")
            ->assertSuccessful();

        $locked->refresh();
        $this->assertSame('daily', $locked->tier);
        $this->assertNull($locked->tier_changed_at);
        $this->assertSame('paused', $member->fresh()->tier);
        $this->assertSame('weekly', $pivot->fresh()->tier);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $site = Site::factory()->create();
        $pivot = TrackedKeyword::factory()->for($site)->create(['keyword' => 'riddle', 'gsc_impressions_28d' => 5]);
        $member = TrackedKeyword::factory()->for($site)->create(['keyword' => 'riddles']);

        $this->artisan('keywords:cluster', ['--dry-run' => true])
            ->expectsOutput("{$site->id}\ten\t{$pivot->id}\triddle\t{$member->id}\triddles\tlexical\t0\twould-pause")
            ->expectsOutput("{$site->id}: 1 groups, 1 would-pause, 0 protected")
            ->assertSuccessful();

        $this->assertSame('weekly', $member->fresh()->tier);
        $this->assertNull($member->fresh()->tier_changed_at);
    }

    public function test_without_site_only_covers_active_sites_with_active_keywords(): void
    {
        $active = Site::factory()->create();
        $inactive = Site::factory()->create(['is_active' => false]);
        $empty = Site::factory()->create();
        TrackedKeyword::factory()->for($active)->create(['keyword' => 'riddle']);
        $kept = TrackedKeyword::factory()->for($inactive)->create(['keyword' => 'riddle']);
        $skipped = TrackedKeyword::factory()->for($inactive)->create(['keyword' => 'riddles']);
        TrackedKeyword::factory()->for($empty)->create(['keyword' => 'riddle', 'active' => false]);

        $this->artisan('keywords:cluster')
            ->expectsOutput("{$active->id}: 0 groups, 0 paused, 0 protected")
            ->doesntExpectOutput("{$inactive->id}: 1 groups, 1 paused, 0 protected")
            ->doesntExpectOutput("{$empty->id}: 0 groups, 0 paused, 0 protected")
            ->assertSuccessful();

        $this->assertSame('weekly', $skipped->fresh()->tier);
        $this->assertSame('weekly', $kept->fresh()->tier);
    }

    public function test_rejects_a_site_option_that_is_not_an_id(): void
    {
        $this->artisan('keywords:cluster', ['--site' => 'abc'])
            ->expectsOutput('--site must be a site ID.')
            ->assertFailed();
    }
}
