<?php

namespace Tests\Feature\Jobs;

use App\Jobs\DetectSerpInsights;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Services\Serp\SerpInsightService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class DetectSerpInsightsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_site_failure_does_not_stop_other_teams_and_inactive_or_empty_sites_are_skipped(): void
    {
        $this->freezeSecond();
        $broken = Site::factory()->create();
        $healthy = Site::factory()->create();
        $inactive = Site::factory()->create(['is_active' => false]);
        Site::factory()->create();
        foreach ([$broken, $healthy, $inactive] as $site) {
            TrackedKeyword::factory()->for($site)->create();
        }
        $this->actingAs(User::factory()->create(['team_id' => $broken->team_id]));
        $service = Mockery::mock(SerpInsightService::class);
        $service->shouldReceive('detectForSite')->once()->withArgs(fn (Site $site): bool => $site->is($broken))->ordered()->andThrow(new RuntimeException('Broken site'));
        $service->shouldReceive('detectForSite')->once()->withArgs(fn (Site $site): bool => $site->is($healthy))->ordered()->andReturn(0);
        Log::spy();

        (new DetectSerpInsights)->handle($service);

        Log::shouldHaveReceived('warning')->once()->with('DetectSerpInsights: site analysis failed', [
            'site_id' => $broken->id, 'team_id' => $broken->team_id, 'error' => 'Broken site',
        ]);
    }
}
