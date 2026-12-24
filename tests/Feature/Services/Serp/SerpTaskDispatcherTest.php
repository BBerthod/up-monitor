<?php

namespace Tests\Feature\Services\Serp;

use App\Models\SerpTask;
use App\Models\TrackedKeyword;
use App\Services\Serp\DataForSeoProvider;
use App\Services\Serp\SerpTaskDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class SerpTaskDispatcherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.dataforseo.login' => 'test-login', 'services.dataforseo.password' => 'test-password']);
        Http::preventStrayRequests();
    }

    public function test_dispatches_selected_keywords_with_adaptive_depth_and_api_cost(): void
    {
        $this->freezeTime();
        $keywords = collect([
            TrackedKeyword::factory()->create(['last_position' => null]),
            TrackedKeyword::factory()->create(['last_position' => 7]),
            TrackedKeyword::factory()->create(['last_position' => 8]),
            TrackedKeyword::factory()->create(['last_position' => 1]),
        ]);
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/dataforseo/posted.json')), true, 512, JSON_THROW_ON_ERROR);
        $template = $fixture['tasks'][0];
        $fixture['tasks'] = $keywords->map(function (TrackedKeyword $keyword) use ($template): array {
            $template['id'] = 'task-'.$keyword->id;
            $template['data']['tag'] = (string) $keyword->id;
            $template['cost'] = 0.001234;

            return $template;
        })->all();
        Http::fakeSequence()->push($fixture);

        $this->assertSame(4, app(SerpTaskDispatcher::class)->dispatch($keywords, 'weekly'));
        $this->assertSame([20, 10, 20, 10], array_column(Http::recorded()[0][0]->data(), 'depth'));
        foreach ($keywords as $index => $keyword) {
            $this->assertDatabaseHas('serp_tasks', [
                'tracked_keyword_id' => $keyword->id,
                'provider' => 'dataforseo', 'provider_task_id' => 'task-'.$keyword->id,
                'cost_usd' => '0.001234', 'status' => SerpTask::STATUS_POSTED,
                'depth' => [20, 10, 20, 10][$index], 'posted_at' => now()->toDateTimeString(),
            ]);
            $this->assertNull($keyword->fresh()->next_check_at);
        }
    }

    public function test_missing_configuration_skips_dispatch_and_logs_why(): void
    {
        config(['services.dataforseo.password' => '']);
        Http::fake();
        Log::spy();
        Log::shouldReceive('channel')->with('serp')->andReturnSelf();
        $this->assertSame(0, app(SerpTaskDispatcher::class)->dispatch(TrackedKeyword::factory()->count(1)->create(), 'daily'));
        Http::assertNothingSent();
        $this->assertDatabaseCount('serp_tasks', 0);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'SERP dispatch deferred' && $context['reason'] === 'not_configured' && $context['count'] === 1);
    }

    public function test_provider_outage_returns_zero_and_logs_a_warning(): void
    {
        $this->mock(DataForSeoProvider::class, function ($mock): void {
            $mock->shouldReceive('isConfigured')->andReturnTrue();
            $mock->shouldReceive('post')->once()->andThrow(new RuntimeException('Provider unavailable'));
        });
        Log::spy();
        Log::shouldReceive('channel')->with('serp')->andReturnSelf();
        $this->assertSame(0, app(SerpTaskDispatcher::class)->dispatch(TrackedKeyword::factory()->count(1)->create(), 'daily'));
        $this->assertDatabaseCount('serp_tasks', 0);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_timed_out_post_is_logged_as_unconfirmed_and_not_saved(): void
    {
        $keyword = TrackedKeyword::factory()->create();
        Http::fakeSequence()->pushFailedConnection('Operation timed out');
        Log::spy();
        Log::shouldReceive('channel')->with('serp')->andReturnSelf();
        $this->assertSame(0, app(SerpTaskDispatcher::class)->dispatch(collect([$keyword]), 'weekly'));
        $this->assertDatabaseCount('serp_tasks', 0);
        Log::shouldHaveReceived('warning')->with('SERP task unconfirmed', [
            'provider' => 'dataforseo', 'tracked_keyword_id' => $keyword->id, 'reason' => 'DataForSEO request failed.',
        ])->once();
        Log::shouldNotHaveReceived('warning', ['SERP task rejected', Mockery::any()]);
    }

    public function test_refused_task_is_logged_and_not_saved(): void
    {
        $keyword = TrackedKeyword::factory()->create();
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/dataforseo/rejected.json')), true, 512, JSON_THROW_ON_ERROR);
        $fixture['tasks'] = [$fixture['tasks'][1]];
        $fixture['tasks'][0]['data']['tag'] = (string) $keyword->id;
        Http::fakeSequence()->push($fixture);
        Log::spy();
        Log::shouldReceive('channel')->with('serp')->andReturnSelf();
        $this->assertSame(0, app(SerpTaskDispatcher::class)->dispatch(collect([$keyword]), 'monthly'));
        $this->assertDatabaseCount('serp_tasks', 0);
        Log::shouldHaveReceived('warning')->with('SERP task rejected', [
            'provider' => 'dataforseo', 'tracked_keyword_id' => $keyword->id, 'reason' => 'Invalid Field: location_code.',
        ])->once();
    }
}
