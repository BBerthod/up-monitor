<?php

namespace Tests\Feature\Jobs;

use App\Jobs\PrunePageMetrics;
use App\Models\SearchSeenPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrunePageMetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_seen_pages_not_seen_for_90_days_are_pruned(): void
    {
        $this->seenPage('https://example.com/stale', daysAgo: 91);
        $this->seenPage('https://example.com/recent', daysAgo: 89);

        (new PrunePageMetrics)->handle();

        $this->assertDatabaseMissing('search_seen_pages', ['page' => 'https://example.com/stale']);
        $this->assertDatabaseHas('search_seen_pages', ['page' => 'https://example.com/recent']);
    }

    private function seenPage(string $page, int $daysAgo): void
    {
        SearchSeenPage::create([
            'site' => 'example.com',
            'page' => $page,
            'page_hash' => hash('sha256', $page),
            'impressions' => 5,
            'clicks' => 0,
            'first_seen_at' => now()->subDays($daysAgo + 10),
            'last_seen_at' => now()->subDays($daysAgo),
        ]);
    }
}
