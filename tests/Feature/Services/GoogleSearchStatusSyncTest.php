<?php

namespace Tests\Feature\Services;

use App\Models\SearchEngineUpdate;
use App\Services\Seo\GoogleSearchStatusSync;
use App\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class GoogleSearchStatusSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        CircuitBreaker::reset('google-search-status');
    }

    private function incident(array $overrides = []): array
    {
        return $overrides + [
            'id' => 'core-2026',
            'external_desc' => 'November 2026 core update',
            'begin' => '2026-11-10T18:06:00+00:00',
            'service_name' => 'Ranking',
            'uri' => 'incidents/core-2026',
        ];
    }

    public function test_it_ignores_serving_and_upserts_ranking_incidents_with_a_later_end(): void
    {
        $incident = $this->incident();
        Http::fake(['status.search.google.com/*' => Http::sequence()
            ->push([$incident, $this->incident(['id' => 'outage', 'service_name' => 'Serving'])])
            ->push([$incident])
            ->push([$this->incident(['end' => '2026-11-14T09:00:00+00:00'])]),
        ]);
        $sync = app(GoogleSearchStatusSync::class);
        $this->assertSame(1, $sync->sync());
        $update = SearchEngineUpdate::sole();
        $this->assertSame('2026-11-10T18:06:00+00:00', $update->fresh()->started_at->toIso8601String());
        $this->assertNull($update->fresh()->ended_at);
        $this->assertSame('https://status.search.google.com/incidents/core-2026', $update->source_url);
        $this->assertSame(1, $sync->sync());
        $this->assertSame(1, SearchEngineUpdate::count());
        $this->assertSame(1, $sync->sync());
        $this->assertSame('2026-11-14T09:00:00+00:00', $update->fresh()->ended_at->toIso8601String());
        $this->assertSame(1, SearchEngineUpdate::count());
    }

    public function test_kind_is_deduced_from_the_name(): void
    {
        Http::fake(['status.search.google.com/*' => Http::response([
            $this->incident(['id' => 'a', 'external_desc' => 'November CORE update']),
            $this->incident(['id' => 'b', 'external_desc' => 'Spam update']),
            $this->incident(['id' => 'c', 'external_desc' => 'Discover update']),
            $this->incident(['id' => 'd', 'external_desc' => 'Ranking issue']),
        ])]);
        $this->assertSame(4, app(GoogleSearchStatusSync::class)->sync());
        $this->assertSame(['core', 'spam', 'discover', 'other'], SearchEngineUpdate::orderBy('external_id')->pluck('kind')->all());
    }

    public function test_errors_and_invalid_feeds_are_logged_without_throwing_or_writing(): void
    {
        Log::spy();
        Http::fake(['status.search.google.com/*' => Http::sequence()
            ->push([], 503)
            ->push('invalid json')
            ->push(['unexpected' => []])
            ->push([$this->incident(), $this->incident(['id' => 'bad', 'begin' => 'bad date'])]),
        ]);
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame(0, app(GoogleSearchStatusSync::class)->sync());
        }
        $this->assertSame(0, SearchEngineUpdate::count());
        Log::shouldHaveReceived('warning')->times(4);
    }

    public function test_an_open_circuit_skips_the_feed(): void
    {
        Http::fake();
        CircuitBreaker::recordFailure('google-search-status', 1);
        $this->assertSame(0, app(GoogleSearchStatusSync::class)->sync());
        Http::assertNothingSent();
    }
}
