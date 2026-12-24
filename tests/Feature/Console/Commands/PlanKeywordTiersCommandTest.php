<?php

namespace Tests\Feature\Console\Commands;

use App\Models\Site;
use App\Models\TrackedKeyword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanKeywordTiersCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_plans_only_active_sites_and_prints_one_line_per_site(): void
    {
        $this->freezeSecond();
        $active = Site::factory()->create();
        $inactive = Site::factory()->create(['is_active' => false]);
        $keyword = TrackedKeyword::factory()->for($active)->create();
        $ignored = TrackedKeyword::factory()->for($inactive)->create();

        $this->artisan('keywords:plan')->expectsOutput("{$active->id}: 0 daily, 0 weekly, 1 monthly; 1 changes")->assertSuccessful();
        $this->assertSame('monthly', $keyword->fresh()->tier);
        $this->assertSame('weekly', $ignored->fresh()->tier);
    }

    public function test_can_plan_a_single_site_and_rejects_invalid_ids(): void
    {
        $this->freezeSecond();
        $selected = TrackedKeyword::factory()->create();
        $other = TrackedKeyword::factory()->create();
        $this->artisan('keywords:plan', ['--site' => $selected->site_id])->assertSuccessful();
        $this->assertSame('monthly', $selected->fresh()->tier);
        $this->assertSame('weekly', $other->fresh()->tier);
        $this->artisan('keywords:plan', ['--site' => 'invalid'])->assertFailed();
    }
}
