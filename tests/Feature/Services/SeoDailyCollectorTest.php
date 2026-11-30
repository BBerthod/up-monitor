<?php

namespace Tests\Feature\Services;

use App\Enums\SearchEngine;
use App\Models\SeoDaily;
use App\Models\Site;
use App\Services\SeoDailyCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SeoDailyCollectorTest extends TestCase
{
    use RefreshDatabase;

    private SeoDailyCollector $collector;

    protected function setUp(): void
    {
        parent::setUp();

        $resource = @openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($resource === false || ! @openssl_pkey_export($resource, $pem) || $pem === '') {
            $this->markTestSkipped('OpenSSL RSA key generation unavailable in this environment.');
        }

        config([
            'services.google.client_email' => 'test-sa@test-project.iam.gserviceaccount.com',
            'services.google.private_key' => $pem,
            'services.bing.api_key' => 'fake-bing-key',
        ]);

        Carbon::setTestNow('2026-11-11 10:00:00');

        $this->collector = app(SeoDailyCollector::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function fakeGoogle(array $rows, int $status = 200): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]),
            'www.googleapis.com/webmasters/*' => Http::response(['rows' => $rows], $status),
        ]);
    }

    private function gscRow(string $day, float $clicks, float $impressions, float $ctr = 0.1, float $position = 12.345): array
    {
        return ['keys' => [$day], 'clicks' => $clicks, 'impressions' => $impressions, 'ctr' => $ctr, 'position' => $position];
    }

    public function test_google_rows_are_upserted_and_replaying_updates_without_duplicating(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]),
            'www.googleapis.com/webmasters/*' => Http::sequence()
                ->push(['rows' => [
                    $this->gscRow('2026-11-01', 10, 100, 0.1),
                    $this->gscRow('2026-11-02', 20, 400, 0.05, 8.5),
                ]])
                ->push(['rows' => [$this->gscRow('2026-11-01', 15, 150, 0.1, 9.0)]]),
        ]);

        $written = $this->collector->collectGoogle($site, now()->subDays(10), now()->subDays(2));

        $this->assertSame(2, $written);
        $this->assertSame(2, SeoDaily::count());

        $second = $this->collector->collectGoogle($site, now()->subDays(10), now()->subDays(2));

        $this->assertSame(1, $second);

        $this->assertSame(2, SeoDaily::count());
        $row = SeoDaily::where('site_id', $site->id)->whereDate('day', '2026-11-01')->sole();
        $this->assertSame(SearchEngine::GOOGLE, $row->engine);
        $this->assertSame(15, $row->clicks);
        $this->assertSame(150, $row->impressions);
        $this->assertSame(9.0, $row->position);
    }

    public function test_google_request_carries_the_date_dimension_and_property(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $this->fakeGoogle([]);

        $this->collector->collectGoogle($site, now()->subDays(10), now()->subDays(2));

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'searchAnalytics/query')
            && str_contains($r->url(), urlencode('sc-domain:example.com'))
            && $r['dimensions'] === ['date']
            && $r['rowLimit'] === 25000
            && $r['aggregationType'] === 'byProperty'
            && $r['startDate'] === '2026-11-01'
            && $r['endDate'] === '2026-11-09');
    }

    public function test_collect_backfills_480_days_the_first_time_then_10_days(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $this->fakeGoogle([$this->gscRow('2026-11-01', 10, 100)]);

        $first = $this->collector->collect($site);

        $this->assertSame(1, $first['google']);
        $this->assertSame(0, $first['bing']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'searchAnalytics/query')
            && $r['startDate'] === now()->subDays(480)->format('Y-m-d')
            && $r['endDate'] === now()->subDays(2)->format('Y-m-d'));

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]),
            'www.googleapis.com/webmasters/*' => Http::response(['rows' => []]),
        ]);

        $this->collector->collect($site);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'searchAnalytics/query')
            && $r['startDate'] === now()->subDays(10)->format('Y-m-d'));
    }

    public function test_forced_window_overrides_the_default(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $this->fakeGoogle([]);

        $this->collector->collect($site, 30);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'searchAnalytics/query')
            && $r['startDate'] === now()->subDays(30)->format('Y-m-d'));
    }

    public function test_google_error_response_returns_zero_and_logs_without_throwing(): void
    {
        Log::spy();
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $this->fakeGoogle([], 500);

        $this->assertSame(0, $this->collector->collectGoogle($site, now()->subDays(10), now()->subDays(2)));
        $this->assertSame(0, SeoDaily::count());
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_google_without_token_returns_zero(): void
    {
        config(['services.google.client_email' => null]);
        Http::fake();
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);

        $this->assertSame(0, $this->collector->collectGoogle($site, now()->subDays(10), now()->subDays(2)));
        Http::assertNothingSent();
    }

    public function test_google_without_property_and_without_domain_returns_zero(): void
    {
        $site = Site::factory()->create(['gsc_property' => null, 'primary_domain' => '', 'domains' => []]);
        Http::fake();

        $this->assertSame(0, $this->collector->collectGoogle($site, now()->subDays(10), now()->subDays(2)));
        Http::assertNothingSent();
    }

    public function test_google_without_property_falls_back_to_the_primary_domain(): void
    {
        $site = Site::factory()->create(['gsc_property' => null, 'primary_domain' => 'shop.example.com', 'domains' => ['shop.example.com']]);
        $this->fakeGoogle([$this->gscRow('2026-11-01', 1, 10)]);

        $this->assertSame(1, $this->collector->collectGoogle($site, now()->subDays(10), now()->subDays(2)));

        Http::assertSent(fn (Request $r) => str_contains($r->url(), urlencode('https://shop.example.com/')));
    }

    public function test_bing_stores_every_day_with_a_null_ctr_at_zero_impressions(): void
    {
        $site = Site::factory()->create(['bing_url' => 'https://example.com']);

        Http::fake([
            'ssl.bing.com/*' => Http::response(['d' => [
                ['Date' => '/Date(1762819200000)/', 'Clicks' => 5, 'Impressions' => 200],
                ['Date' => '/Date(1762905600000-0700)/', 'Clicks' => 0, 'Impressions' => 0],
                ['Date' => 'garbage', 'Clicks' => 9, 'Impressions' => 9],
            ]]),
        ]);

        $this->assertSame(2, $this->collector->collectBing($site));

        $rows = SeoDaily::where('site_id', $site->id)->orderBy('day')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('2025-11-11', $rows[0]->day->toDateString());
        $this->assertSame('2025-11-12', $rows[1]->day->toDateString());
        $this->assertSame(SearchEngine::BING, $rows[0]->engine);
        $this->assertSame(5, $rows[0]->clicks);
        $this->assertSame(200, $rows[0]->impressions);
        $this->assertSame(0.025, $rows[0]->ctr);
        $this->assertNull($rows[0]->position);
        $this->assertSame(0, $rows[1]->impressions);
        $this->assertNull($rows[1]->ctr);
    }

    public function test_bing_without_url_or_key_returns_zero(): void
    {
        Http::fake();

        $this->assertSame(0, $this->collector->collectBing(Site::factory()->create(['bing_url' => null])));

        config(['services.bing.api_key' => null]);
        $this->assertSame(0, $this->collector->collectBing(Site::factory()->create(['bing_url' => 'https://example.com'])));

        Http::assertNothingSent();
    }

    public function test_bing_error_returns_zero(): void
    {
        Http::fake(['ssl.bing.com/*' => Http::response('nope', 503)]);

        $this->assertSame(0, $this->collector->collectBing(Site::factory()->create(['bing_url' => 'https://example.com'])));
    }
}
