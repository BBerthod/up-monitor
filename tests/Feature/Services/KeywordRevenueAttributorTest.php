<?php

namespace Tests\Feature\Services;

use App\Models\PageRevenueDaily;
use App\Models\SerpSnapshot;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\Keywords\KeywordRevenueAttributor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class KeywordRevenueAttributorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    public function test_target_url_takes_precedence_and_the_latest_snapshot_is_the_fallback(): void
    {
        $site = Site::factory()->create();
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/target', 'total_revenue' => 12, 'ad_revenue' => 3]);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/latest', 'total_revenue' => 30, 'ad_revenue' => 2]);
        $targeted = TrackedKeyword::factory()->for($site)->create(['target_url' => 'https://example.com/target/']);
        $fallback = TrackedKeyword::factory()->for($site)->create(['target_url' => null]);
        foreach ([$targeted, $fallback] as $keyword) {
            SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDays(2), 'our_url' => 'https://example.com/old']);
            SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDay(), 'our_url' => 'https://example.com/latest?ref=serp']);
        }
        $missing = TrackedKeyword::factory()->for($site)->create(['target_url' => null, 'monthly_revenue' => 99]);
        $unseen = TrackedKeyword::factory()->for($site)->create(['target_url' => 'https://example.com/unseen', 'monthly_revenue' => 99]);
        $this->assertSame(4, app(KeywordRevenueAttributor::class)->attribute($site));
        $this->assertSame('15.00', $targeted->fresh()->monthly_revenue);
        $this->assertSame('32.00', $fallback->fresh()->monthly_revenue);
        $this->assertNull($missing->fresh()->monthly_revenue);
        $this->assertSame('0.00', $unseen->fresh()->monthly_revenue);
    }

    public function test_a_site_without_active_keywords_does_not_read_its_page_revenue(): void
    {
        // fr.examplestore.com, 15/12: no keyword, ~2,000 pages a day, worker out of memory.
        $site = Site::factory()->create();
        foreach (['/a', '/b', '/c'] as $path) {
            PageRevenueDaily::factory()->for($site)->create(['page_path' => $path]);
        }
        TrackedKeyword::factory()->for($site)->create(['active' => false, 'monthly_revenue' => 7]);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->assertSame(0, app(KeywordRevenueAttributor::class)->attribute($site));

        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'page_revenue_daily'))));
    }

    public function test_page_revenue_is_summed_without_hydrating_a_model_per_page(): void
    {
        $site = Site::factory()->create();
        foreach (['/a', '/b', '/c'] as $path) {
            PageRevenueDaily::factory()->for($site)->create(['page_path' => $path, 'total_revenue' => 4, 'ad_revenue' => 1]);
        }
        $keyword = TrackedKeyword::factory()->for($site)->create(['target_url' => 'https://example.com/b']);
        $hydrated = 0;
        Event::listen('eloquent.retrieved: '.PageRevenueDaily::class, function () use (&$hydrated): void {
            $hydrated++;
        });

        $this->assertSame(1, app(KeywordRevenueAttributor::class)->attribute($site));

        $this->assertSame(0, $hydrated);
        $this->assertSame('5.00', $keyword->fresh()->monthly_revenue);
    }

    public function test_normalization_window_and_shared_pages_without_n_plus_one_queries(): void
    {
        $site = Site::factory()->create();
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/shared/?utm=x', 'day' => now()->subDays(30), 'total_revenue' => 12, 'ad_revenue' => 3]);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/shared', 'day' => now()->subDay(), 'total_revenue' => 20, 'ad_revenue' => 4]);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/shared', 'day' => now()->subDays(31), 'total_revenue' => 100]);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/shared', 'day' => now(), 'total_revenue' => 100]);
        PageRevenueDaily::factory()->create(['page_path' => '/shared', 'total_revenue' => 100]);
        $keywords = TrackedKeyword::factory()->count(10)->for($site)->create(['target_url' => 'https://example.com/shared/?q=x']);
        $inactive = TrackedKeyword::factory()->for($site)->create(['active' => false, 'target_url' => 'https://example.com/shared', 'monthly_revenue' => 7]);
        $foreign = TrackedKeyword::factory()->create(['monthly_revenue' => 9]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame(10, app(KeywordRevenueAttributor::class)->attribute($site));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertLessThanOrEqual(4, count($queries));
        foreach ($keywords as $keyword) {
            $this->assertSame('39.00', $keyword->fresh()->monthly_revenue);
        }
        $this->assertSame('7.00', $inactive->fresh()->monthly_revenue);
        $this->assertSame('9.00', $foreign->fresh()->monthly_revenue);
    }
}
