<?php

namespace Tests\Feature\Jobs;

use App\Jobs\CollectSeoDetails;
use App\Models\Site;
use App\Services\Keywords\KeywordRevenueAttributor;
use App\Services\Keywords\TrackedKeywordDailyCollector;
use App\Services\Seo\AiReferralCollector;
use App\Services\Seo\PageRevenueCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class CollectSeoDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-11 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_its_timeout_leaves_room_for_the_heavy_reads_under_retry_after(): void
    {
        $job = new CollectSeoDetails(Site::factory()->create());

        $this->assertSame('default', $job->queue);
        $this->assertSame(1, $job->tries);
        $this->assertGreaterThan(180, $job->timeout);
        $this->assertLessThan((int) config('queue.connections.redis.retry_after'), $job->timeout);
    }

    public function test_a_failing_keyword_collection_does_not_skip_the_other_reads(): void
    {
        Log::spy();
        $site = Site::factory()->create();
        $this->mock(TrackedKeywordDailyCollector::class, function (MockInterface $mock) use ($site): void {
            $mock->shouldReceive('collect')->once()->with($site)->andThrow(new RuntimeException('keyword failure'));
        });
        $this->mock(AiReferralCollector::class, fn (MockInterface $mock) => $mock->shouldReceive('collect')->once()->andReturn(0));
        $this->mock(PageRevenueCollector::class, fn (MockInterface $mock) => $mock->shouldReceive('collect')->once()->andReturn(0));

        app()->call([new CollectSeoDetails($site), 'handle']);

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'CollectSeoDetails: keyword collection failed'
            && $context['site_id'] === $site->id)->once();
        Log::shouldHaveReceived('info')->withArgs(fn (string $message) => $message === 'CollectSeoDetails: completed')->once();
    }

    public function test_ai_collection_reads_the_last_three_complete_days_and_isolates_failures(): void
    {
        $this->freezeSecond();
        $site = Site::factory()->create();
        Log::spy();
        $this->mock(AiReferralCollector::class, function (MockInterface $mock) use ($site): void {
            $mock->shouldReceive('collect')->once()->withArgs(fn ($candidate, $from, $to) => $candidate->id === $site->id
                && $from->toDateTimeString() === now()->subDays(3)->startOfDay()->toDateTimeString()
                && $to->toDateTimeString() === now()->subDay()->startOfDay()->toDateTimeString())
                ->andThrow(new RuntimeException('GA4 unavailable'));
        });

        app()->call([new CollectSeoDetails($site), 'handle']);

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'CollectSeoDetails: AI referral collection failed'
            && $context['site_id'] === $site->id)->once();
        Log::shouldHaveReceived('info')->withArgs(fn (string $message) => $message === 'CollectSeoDetails: completed')->once();
    }

    public function test_page_revenue_reads_three_complete_days_then_attributes_keywords(): void
    {
        $this->freezeSecond();
        $site = Site::factory()->create();
        $this->mock(PageRevenueCollector::class, function (MockInterface $mock) use ($site): void {
            $mock->shouldReceive('collect')->once()->withArgs(fn ($candidate, $from, $to) => $candidate->id === $site->id
                && $from->toDateTimeString() === now()->subDays(3)->startOfDay()->toDateTimeString()
                && $to->toDateTimeString() === now()->subDay()->startOfDay()->toDateTimeString())
                ->globally()->ordered()->andReturn(2);
        });
        $this->mock(KeywordRevenueAttributor::class, function (MockInterface $mock) use ($site): void {
            $mock->shouldReceive('attribute')->once()->with($site)->globally()->ordered()->andReturn(1);
        });

        app()->call([new CollectSeoDetails($site), 'handle']);
    }

    public function test_a_failing_revenue_collection_skips_the_attribution_and_is_logged(): void
    {
        $this->freezeSecond();
        $site = Site::factory()->create();
        Log::spy();
        $this->mock(PageRevenueCollector::class, function (MockInterface $mock): void {
            $mock->shouldReceive('collect')->once()->andThrow(new RuntimeException('Revenue unavailable'));
        });
        $this->mock(KeywordRevenueAttributor::class, fn (MockInterface $mock) => $mock->shouldNotReceive('attribute'));

        app()->call([new CollectSeoDetails($site), 'handle']);

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'CollectSeoDetails: page revenue collection failed'
            && $context['site_id'] === $site->id)->once();
        Log::shouldHaveReceived('info')->withArgs(fn (string $message) => $message === 'CollectSeoDetails: completed')->once();
    }
}
