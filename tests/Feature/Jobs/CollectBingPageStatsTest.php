<?php

namespace Tests\Feature\Jobs;

use App\Jobs\CollectBingPageStats;
use App\Jobs\CollectBingPageStatsForSite;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CollectBingPageStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 05:45:00');
        config(['services.bing.api_key' => 'fake-bing-key', 'monitoring.bing_page_stats.spacing_minutes' => 10]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_each_site_is_taken_once_a_week_on_its_day_and_spaced(): void
    {
        Queue::fake();
        $this->assertSame(3, now()->dayOfWeek, 'Fixture: a Wednesday.');
        $first = Site::factory()->create(['id' => 3, 'bing_url' => 'https://a.example.com/']);
        $second = Site::factory()->create(['id' => 10, 'bing_url' => 'https://b.example.com/']);
        Site::factory()->create(['id' => 4, 'bing_url' => 'https://d.example.com/']);
        Site::factory()->create(['id' => 17, 'bing_url' => null]);
        Site::factory()->create(['id' => 24, 'bing_url' => 'https://c.example.com/', 'is_active' => false]);

        (new CollectBingPageStats)->handle();

        Queue::assertPushed(CollectBingPageStatsForSite::class, 2);
        Queue::assertPushed(CollectBingPageStatsForSite::class, fn ($job) => $job->site->is($first)
            && $job->delay->equalTo(now()));
        Queue::assertPushed(CollectBingPageStatsForSite::class, fn ($job) => $job->site->is($second)
            && $job->delay->equalTo(now()->addMinutes(10)));

        // Over a whole week, the site of another day is taken exactly once.
        Queue::fake();
        for ($day = 0; $day < 7; $day++) {
            Carbon::setTestNow(Carbon::parse('2026-12-13 05:45:00')->addDays($day));
            (new CollectBingPageStats)->handle();
        }
        Queue::assertPushed(CollectBingPageStatsForSite::class, fn ($job) => $job->site->id === 4);
        Queue::assertPushed(CollectBingPageStatsForSite::class, 3);
    }

    public function test_nothing_is_dispatched_without_an_api_key(): void
    {
        Queue::fake();
        config(['services.bing.api_key' => null]);
        Site::factory()->create(['bing_url' => 'https://a.example.com/']);

        (new CollectBingPageStats)->handle();

        Queue::assertNothingPushed();
    }
}
