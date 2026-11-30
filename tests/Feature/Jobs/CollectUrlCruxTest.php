<?php

namespace Tests\Feature\Jobs;

use App\Jobs\CollectUrlCrux;
use App\Jobs\CollectUrlCruxForSite;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Services\Seo\UrlCruxCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CollectUrlCruxTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_dispatches_one_job_per_eligible_site_across_teams(): void
    {
        Queue::fake();
        $first = Site::factory()->create(['gsc_property' => 'sc-domain:first.example']);
        $second = Site::factory()->create(['gsc_property' => 'sc-domain:second.example']);
        $inactive = Site::factory()->create(['is_active' => false, 'gsc_property' => 'sc-domain:inactive.example']);
        Site::factory()->create();
        foreach ([$first, $second, $inactive] as $site) {
            TrackedKeyword::factory()->for($site)->create(['tier' => 'daily', 'target_url' => 'https://example.com/page']);
        }
        TrackedKeyword::factory()->for($first)->create(['target_url' => 'https://example.com/other']);
        $paused = Site::factory()->create(['gsc_property' => 'sc-domain:paused.example']);
        TrackedKeyword::factory()->for($paused)->create(['tier' => 'paused', 'target_url' => 'https://example.com/paused']);
        $disabled = Site::factory()->create(['gsc_property' => 'sc-domain:disabled.example']);
        TrackedKeyword::factory()->for($disabled)->create(['active' => false, 'target_url' => 'https://example.com/disabled']);
        $this->actingAs(User::factory()->create(['team_id' => $first->team_id]));

        app()->call([new CollectUrlCrux, 'handle']);

        Queue::assertPushed(CollectUrlCruxForSite::class, 2);
        foreach ([$first, $second] as $site) {
            Queue::assertPushedOn(
                'monitors',
                CollectUrlCruxForSite::class,
                fn (CollectUrlCruxForSite $job): bool => $job->site->is($site),
            );
        }
    }

    public function test_the_site_job_calls_the_collector(): void
    {
        $site = Site::factory()->create();
        $collector = Mockery::mock(UrlCruxCollector::class);
        $collector->shouldReceive('collect')->once()->with($site)->andReturn(1);

        (new CollectUrlCruxForSite($site))->handle($collector);
    }

    public function test_a_collection_error_is_logged_without_throwing(): void
    {
        $site = Site::factory()->create();
        $collector = Mockery::mock(UrlCruxCollector::class);
        $collector->shouldReceive('collect')->once()->andThrow(new RuntimeException('Broken site'));
        Log::spy();

        (new CollectUrlCruxForSite($site))->handle($collector);

        Log::shouldHaveReceived('warning')->once()->with('CollectUrlCrux: site collection failed', [
            'site_id' => $site->id, 'error' => 'Broken site',
        ]);
    }
}
