<?php

namespace Tests\Feature\Services;

use App\Enums\KpiSource;
use App\Models\AdSenseOAuthConnection;
use App\Models\KpiSnapshot;
use App\Models\Site;
use App\Models\Team;
use App\Services\AdSenseCollector;
use App\Services\AdSenseOAuthService;
use App\Services\KpiCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tests for AdSenseCollector::collectForSite().
 *
 * This is the first service in Up to record an actual monetary figure. Until
 * now every "revenue" signal was a proxy derived from GSC clicks, which cannot
 * tell a page that earns from one that does not — nor see a revenue collapse
 * that leaves traffic untouched.
 *
 * The service-account credentials are faked through config so no real token
 * exchange is attempted; the token endpoint is stubbed alongside the API.
 */
class AdSenseCollectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Minimal viable service-account config. The private key must be a real
        // RSA key because the JWT is genuinely signed before the (faked) token
        // exchange — a dummy string would fail at openssl_sign().
        config([
            'services.google.client_email' => 'up@example.iam.gserviceaccount.com',
            'services.google.private_key' => $this->generatePrivateKey(),
            'services.adsense.account_id' => 'pub-0000000000000000',
        ]);
    }

    private function generatePrivateKey(): string
    {
        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        openssl_pkey_export($resource, $key);

        return $key;
    }

    private function makeService(): AdSenseCollector
    {
        return new AdSenseCollector(app(KpiCollector::class), app(AdSenseOAuthService::class));
    }

    private function makeSite(?array $adNetworks = ['adsense']): Site
    {
        return Site::factory()->create([
            'team_id' => Team::factory()->create()->id,
            'primary_domain' => 'example.com',
            'domains' => ['example.com'],
            'ad_networks' => $adNetworks,
            'is_active' => true,
        ]);
    }

    /**
     * A realistic reports:generate response.
     */
    private function reportResponse(
        string $earnings = '42.5',
        string $impressions = '15000',
        string $requests = '20000',
        string $rpm = '2.83',
    ): array {
        return [
            'headers' => [
                ['name' => 'DOMAIN_NAME'],
                ['name' => 'ESTIMATED_EARNINGS'],
                ['name' => 'IMPRESSIONS'],
                ['name' => 'AD_REQUESTS'],
                ['name' => 'IMPRESSIONS_RPM'],
            ],
            'rows' => [
                ['cells' => [
                    ['value' => 'example.com'],
                    ['value' => $earnings],
                    ['value' => $impressions],
                    ['value' => $requests],
                    ['value' => $rpm],
                ]],
            ],
        ];
    }

    private function fakeGoogle(array $reportBody, int $status = 200): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token'], 200),
            'adsense.googleapis.com/*' => Http::response($reportBody, $status),
        ]);
    }

    public function test_page_report_maps_www_and_canonical_paths_and_ignores_unknown_hosts(): void
    {
        $this->freezeSecond();
        $site = $this->makeSite();
        $day = now()->subDay()->toDateString();
        $this->fakeGoogle([
            'headers' => [['name' => 'PAGE_URL'], ['name' => 'ESTIMATED_EARNINGS', 'currencyCode' => 'EUR'], ['name' => 'DATE']],
            'rows' => array_map(fn ($url) => ['cells' => [['value' => $url], ['value' => '1.2500'], ['value' => $day]]], [
                'https://www.example.com/canonical/?utm_source=test', 'https://example.com/canonical/#fragment', 'https://unknown.test/ignored',
            ]),
        ]);
        $collector = $this->makeService();
        $this->assertSame(1, $collector->collectPageRevenue($site, now()->subDay(), now()->subDay()));
        $this->assertDatabaseHas('adsense_page_revenue_daily', ['site_id' => $site->id, 'page_path' => '/canonical', 'estimated_earnings' => '2.5000', 'currency' => 'EUR']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'dimensions=DATE&dimensions=PAGE_URL&metrics=ESTIMATED_EARNINGS'));
        $collector->collectPageRevenue($site, now()->subDay(), now()->subDay());
        $this->assertDatabaseCount('adsense_page_revenue_daily', 1);
        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeGoogle(['error' => []], 500);
        $this->assertNull($collector->collectPageRevenue($site, now()->subDay(), now()->subDay()));
        $this->assertDatabaseCount('adsense_page_revenue_daily', 1);
    }

    public function test_page_report_refuses_history_outside_thirty_days(): void
    {
        Http::fake();
        $site = $this->makeSite();
        $this->expectException(\InvalidArgumentException::class);
        $this->makeService()->pageRevenueReport($site, now()->subDays(31), now()->subDay());
    }

    public function test_truncated_page_report_does_not_replace_stored_rows(): void
    {
        $site = $this->makeSite();
        $this->fakeGoogle(['headers' => [['name' => 'DATE'], ['name' => 'PAGE_URL'], ['name' => 'ESTIMATED_EARNINGS']], 'rows' => [], 'totalMatchedRows' => '100001']);
        $this->assertNull($this->makeService()->collectPageRevenue($site, now()->subDay(), now()->subDay()));
    }

    public function test_declared_subdomains_and_aliases_match_but_other_subdomains_do_not(): void
    {
        $site = $this->makeSite();
        $site->update(['primary_domain' => 'fr.examplestore.com', 'domains' => ['fr.examplestore.com', 'alias.example.com', '{locale}.examplestore.com']]);
        $this->fakeGoogle($this->pageReport(['https://www.fr.examplestore.com/article/?x=1', 'https://alias.example.com/alias/', 'https://de.examplestore.com/foreign/']));
        $this->assertSame(2, $this->makeService()->collectPageRevenue($site, now()->subDay(), now()->subDay()));
        $this->assertDatabaseHas('adsense_page_revenue_daily', ['site_id' => $site->id, 'page_path' => '/article']);
        $this->assertDatabaseMissing('adsense_page_revenue_daily', ['page_path' => '/foreign']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'reportingTimeZone=ACCOUNT_TIME_ZONE'));
    }

    public function test_page_report_filters_the_account_report_on_the_site_hosts(): void
    {
        $site = $this->makeSite();
        $site->update(['primary_domain' => 'fr.examplestore.com', 'domains' => ['www.fr.examplestore.com', 'alias.example.com', '{locale}.examplestore.com']]);
        $this->fakeGoogle($this->pageReport([]));
        $this->assertSame([], $this->makeService()->pageRevenueReport($site, now()->subDay(), now()->subDay()));
        $expected = 'filters='.rawurlencode('DOMAIN_NAME==fr.examplestore.com,DOMAIN_NAME==www.fr.examplestore.com,DOMAIN_NAME==alias.example.com,DOMAIN_NAME==www.alias.example.com');
        Http::assertSent(function ($request) use ($expected) {
            if (! str_contains($request->url(), 'reports:generate')) {
                return false;
            }
            $this->assertStringContainsString($expected, $request->url());
            $this->assertSame(1, substr_count($request->url(), 'filters='));
            $this->assertStringNotContainsString('locale', urldecode($request->url()));

            return true;
        });
    }

    private function pageReport(array $urls): array
    {
        return [
            'headers' => [['name' => 'DATE'], ['name' => 'PAGE_URL'], ['name' => 'ESTIMATED_EARNINGS', 'currencyCode' => 'EUR']],
            'rows' => array_map(fn ($url) => ['cells' => [['value' => now()->subDay()->toDateString()], ['value' => $url], ['value' => '1.0000']]], $urls),
        ];
    }

    public function test_empty_cells_preserve_indexes_and_all_ignored_rows_preserve_storage(): void
    {
        $site = $this->makeSite();
        $report = $this->pageReport(['https://example.com/zero/', 'https://example.com/ignored/']);
        $report['rows'][0]['cells'][2] = [];
        $report['rows'][1]['cells'][1] = [];
        $this->fakeGoogle($report);
        $this->assertSame(1, $this->makeService()->collectPageRevenue($site, now()->subDay(), now()->subDay()));
        $this->assertDatabaseHas('adsense_page_revenue_daily', ['page_path' => '/zero', 'estimated_earnings' => 0]);
        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeGoogle($this->pageReport(['https://foreign.example.com/']));
        \Illuminate\Support\Facades\Log::spy();
        $this->assertNull($this->makeService()->collectPageRevenue($site, now()->subDay(), now()->subDay()));
        $this->assertDatabaseCount('adsense_page_revenue_daily', 1);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('AdSenseCollector: all page report rows were ignored', ['site_id' => $site->id])->once();
    }

    public function test_page_upsert_preserves_identity_and_deletes_only_stale_rows_in_the_window(): void
    {
        $site = $this->makeSite();
        $this->fakeGoogle($this->pageReport(['https://example.com/keep/', 'https://example.com/stale/']));
        $collector = $this->makeService();
        $collector->collectPageRevenue($site, now()->subDay(), now()->subDay());
        $before = \App\Models\AdSensePageRevenueDaily::where('page_path', '/keep')->first();
        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeGoogle($this->pageReport(['https://example.com/keep/']));
        $collector->collectPageRevenue($site, now()->subDay(), now()->subDay());
        $this->assertDatabaseCount('adsense_page_revenue_daily', 1);
        $this->assertSame($before->id, \App\Models\AdSensePageRevenueDaily::first()->id);
    }

    public function test_only_transient_http_errors_open_the_page_circuit(): void
    {
        $site = $this->makeSite();
        $key = 'adsense-page:pub-0000000000000000';
        foreach ([400, 403, 429, 500] as $status) {
            \App\Support\CircuitBreaker::reset($key);
            Http::swap(new \Illuminate\Http\Client\Factory);
            $this->fakeGoogle(['error' => []], $status);
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $this->assertNull($this->makeService()->pageRevenueReport($site, now()->subDay(), now()->subDay()));
            }
            $this->assertSame(in_array($status, [429, 500]), \App\Support\CircuitBreaker::isOpen($key));
        }
    }

    public function test_truncation_and_malformed_rows_do_not_open_the_circuit(): void
    {
        $site = $this->makeSite();
        $malformed = $this->pageReport(['https://example.com/']);
        $malformed['rows'][0]['cells'][0] = [];
        $truncated = $this->pageReport([]);
        $truncated['totalMatchedRows'] = 1;
        foreach ([$malformed, $truncated] as $report) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            $this->fakeGoogle($report);
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $this->assertNull($this->makeService()->pageRevenueReport($site, now()->subDay(), now()->subDay()));
            }
            $this->assertFalse(\App\Support\CircuitBreaker::isOpen('adsense-page:pub-0000000000000000'));
        }
    }

    public function test_network_errors_open_the_page_circuit(): void
    {
        $site = $this->makeSite();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
            'adsense.googleapis.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('network unavailable'),
        ]);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->assertNull($this->makeService()->pageRevenueReport($site, now()->subDay(), now()->subDay()));
        }
        $this->assertTrue(\App\Support\CircuitBreaker::isOpen('adsense-page:pub-0000000000000000'));
    }

    public function test_collection_splits_the_window_into_at_most_seven_day_reports(): void
    {
        $site = $this->makeSite();
        $windows = [];
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'fake-token']),
            'adsense.googleapis.com/*' => function ($request) use (&$windows) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
                $from = \Carbon\CarbonImmutable::create($query['startDate_year'], $query['startDate_month'], $query['startDate_day']);
                $to = \Carbon\CarbonImmutable::create($query['endDate_year'], $query['endDate_month'], $query['endDate_day']);
                $windows[] = [$from->toDateString(), $to->toDateString()];
                $this->assertLessThanOrEqual(6, $from->diffInDays($to));

                return Http::response($this->pageReport([]));
            },
        ]);
        $this->assertSame(0, $this->makeService()->collectPageRevenue($site, now()->subDays(30), now()->subDay()));
        $this->assertCount(5, $windows);
        $this->assertSame(now()->subDays(30)->toDateString(), $windows[0][0]);
        $this->assertSame(now()->subDay()->toDateString(), $windows[4][1]);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 1. Real earnings land in kpi_snapshots
    // ──────────────────────────────────────────────────────────────────────

    public function test_persists_earnings_and_derived_fill_rate(): void
    {
        $site = $this->makeSite();
        $this->fakeGoogle($this->reportResponse());

        $written = $this->makeService()->collectForSite($site);

        // 4 API metrics + the derived fill rate.
        $this->assertSame(5, $written);

        $snapshots = KpiSnapshot::where('site', 'example.com')
            ->where('site_id', $site->id)
            ->where('source', KpiSource::ADSENSE->value)
            ->pluck('value', 'metric');

        $this->assertCount(5, $snapshots);
        $this->assertEquals(42.5, (float) $snapshots['earnings_28d']);
        $this->assertEquals(15000, (float) $snapshots['ad_impressions_28d']);
        $this->assertEquals(2.83, (float) $snapshots['rpm_28d']);

        // 15000 / 20000 = 75% fill — the ratio the API does not return, and the
        // one that exposes unfilled inventory.
        $this->assertEquals(75.0, (float) $snapshots['ad_fill_rate_28d']);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 2. "Earned nothing" is recorded, not silently skipped
    // ──────────────────────────────────────────────────────────────────────

    public function test_site_with_no_rows_records_explicit_zeroes(): void
    {
        $site = $this->makeSite();
        $this->fakeGoogle(['headers' => [], 'rows' => []]);

        $written = $this->makeService()->collectForSite($site);

        $this->assertSame(4, $written);

        $earnings = KpiSnapshot::where('site', 'example.com')
            ->where('metric', 'earnings_28d')
            ->first();

        // A site serving nothing is a real state; it must be distinguishable
        // downstream from "we never asked".
        $this->assertNotNull($earnings);
        $this->assertEquals(0.0, (float) $earnings->value);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 3. Sites not on AdSense are skipped before any network call
    // ──────────────────────────────────────────────────────────────────────

    public function test_site_without_adsense_is_skipped(): void
    {
        $site = $this->makeSite(adNetworks: ['taboola']);
        Http::fake();

        $this->assertSame(0, $this->makeService()->collectForSite($site));
        Http::assertNothingSent();
    }

    public function test_site_with_no_ad_networks_is_skipped(): void
    {
        $site = $this->makeSite(adNetworks: null);
        Http::fake();

        $this->assertSame(0, $this->makeService()->collectForSite($site));
        Http::assertNothingSent();
    }

    // ──────────────────────────────────────────────────────────────────────
    // 4. The www. prefix must be stripped from the domain filter
    // ──────────────────────────────────────────────────────────────────────

    public function test_www_prefix_is_stripped_from_the_domain_filter(): void
    {
        $site = $this->makeSite();
        $site->update(['adsense_domain' => 'www.example.com']);

        $this->fakeGoogle($this->reportResponse());

        $this->makeService()->collectForSite($site);

        // DOMAIN_NAME reports the bare host: filtering on "www." matches nothing
        // and is indistinguishable from a site that earned zero.
        Http::assertSent(fn ($request) => str_contains(
            urldecode($request->url()),
            'DOMAIN_NAME==example.com',
        ));
    }

    // ──────────────────────────────────────────────────────────────────────
    // 5. Per-site account overrides the fleet default
    // ──────────────────────────────────────────────────────────────────────

    public function test_site_level_account_id_overrides_the_default(): void
    {
        $site = $this->makeSite();
        $site->update(['adsense_account_id' => 'pub-1111111111111111']);

        $this->fakeGoogle($this->reportResponse());

        $this->makeService()->collectForSite($site);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'pub-1111111111111111'));
    }

    // ──────────────────────────────────────────────────────────────────────
    // 6. Failures are absorbed, never thrown into the queue chain
    // ──────────────────────────────────────────────────────────────────────

    public function test_api_error_is_handled_without_writing_snapshots(): void
    {
        $site = $this->makeSite();
        $this->fakeGoogle(['error' => ['message' => 'forbidden']], status: 403);

        $this->assertSame(0, $this->makeService()->collectForSite($site));
        $this->assertDatabaseMissing('kpi_snapshots', [
            'site' => 'example.com',
            'source' => KpiSource::ADSENSE->value,
        ]);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 7. No credentials configured → silent no-op
    // ──────────────────────────────────────────────────────────────────────

    public function test_missing_account_configuration_is_a_no_op(): void
    {
        config(['services.adsense.account_id' => null]);

        $site = $this->makeSite();
        Http::fake();

        $this->assertSame(0, $this->makeService()->collectForSite($site));
        Http::assertNothingSent();
    }

    // ──────────────────────────────────────────────────────────────────────
    // 8. Metrics are matched by header position, not assumed order
    // ──────────────────────────────────────────────────────────────────────

    public function test_metrics_are_matched_by_header_not_position(): void
    {
        $site = $this->makeSite();

        // Same data, columns reordered — a positional reader would mis-assign
        // every value here.
        $this->fakeGoogle([
            'headers' => [
                ['name' => 'DOMAIN_NAME'],
                ['name' => 'IMPRESSIONS_RPM'],
                ['name' => 'ESTIMATED_EARNINGS'],
                ['name' => 'AD_REQUESTS'],
                ['name' => 'IMPRESSIONS'],
            ],
            'rows' => [
                ['cells' => [
                    ['value' => 'example.com'],
                    ['value' => '2.83'],
                    ['value' => '42.5'],
                    ['value' => '20000'],
                    ['value' => '15000'],
                ]],
            ],
        ]);

        $this->makeService()->collectForSite($site);

        $snapshots = KpiSnapshot::where('site', 'example.com')->pluck('value', 'metric');

        $this->assertEquals(42.5, (float) $snapshots['earnings_28d']);
        $this->assertEquals(2.83, (float) $snapshots['rpm_28d']);
        $this->assertEquals(15000, (float) $snapshots['ad_impressions_28d']);
    }

    // ──────────────────────────────────────────────────────────────────────
    // OAuth connection of the site's team
    // ──────────────────────────────────────────────────────────────────────

    private function connectTeam(Site $site, string $status = 'active'): void
    {
        config([
            'services.adsense.oauth_client_id' => 'client-123.apps.googleusercontent.com',
            'services.adsense.oauth_client_secret' => 'test-client-secret',
        ]);

        AdSenseOAuthConnection::create([
            'team_id' => $site->team_id,
            'refresh_token' => 'team-refresh',
            'status' => $status,
            'connected_at' => now(),
        ]);
    }

    private function fakeGoogleWithOAuth(array $reportBody): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => fn (HttpRequest $request) => Http::response([
                'access_token' => $request['grant_type'] === 'refresh_token' ? 'oauth-token' : 'service-account-token',
                'expires_in' => 3599,
            ]),
            'adsense.googleapis.com/*' => Http::response($reportBody),
        ]);
    }

    public function test_domain_collection_prefers_the_team_oauth_token(): void
    {
        $site = $this->makeSite();
        $this->connectTeam($site);
        $this->fakeGoogleWithOAuth($this->reportResponse());

        $this->assertSame(5, $this->makeService()->collectForSite($site));

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'reports:generate')
            && $request->hasHeader('Authorization', 'Bearer oauth-token'));
        Http::assertNotSent(fn (HttpRequest $request) => ($request['grant_type'] ?? null) === 'urn:ietf:params:oauth:grant-type:jwt-bearer');
    }

    public function test_page_report_prefers_the_team_oauth_token(): void
    {
        $site = $this->makeSite();
        $this->connectTeam($site);
        $this->fakeGoogleWithOAuth(['headers' => [['name' => 'DATE'], ['name' => 'PAGE_URL'], ['name' => 'ESTIMATED_EARNINGS']], 'rows' => []]);

        $this->assertSame([], $this->makeService()->pageRevenueReport($site, now()->subDay(), now()->subDay()));

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'reports:generate')
            && $request->hasHeader('Authorization', 'Bearer oauth-token'));
        Http::assertNotSent(fn (HttpRequest $request) => ($request['grant_type'] ?? null) === 'urn:ietf:params:oauth:grant-type:jwt-bearer');
    }

    public function test_connection_of_another_team_is_not_used(): void
    {
        $site = $this->makeSite();
        $other = $this->makeSite();
        $this->connectTeam($other);
        $this->fakeGoogleWithOAuth($this->reportResponse());

        $this->makeService()->collectForSite($site);

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'reports:generate')
            && $request->hasHeader('Authorization', 'Bearer service-account-token'));
    }

    public function test_connection_in_error_falls_back_to_the_service_account(): void
    {
        $site = $this->makeSite();
        $this->connectTeam($site, 'error');
        $this->fakeGoogleWithOAuth($this->reportResponse());

        $this->makeService()->collectForSite($site);

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'reports:generate')
            && $request->hasHeader('Authorization', 'Bearer service-account-token'));
        Http::assertNotSent(fn (HttpRequest $request) => ($request['grant_type'] ?? null) === 'refresh_token');
    }

    public function test_revoked_grant_falls_back_once_and_is_not_retried(): void
    {
        $site = $this->makeSite();
        $this->connectTeam($site);
        Http::fake([
            'oauth2.googleapis.com/*' => fn (HttpRequest $request) => $request['grant_type'] === 'refresh_token'
                ? Http::response(['error' => 'invalid_grant'], 400)
                : Http::response(['access_token' => 'service-account-token']),
            'adsense.googleapis.com/*' => Http::response($this->reportResponse()),
        ]);
        $collector = $this->makeService();

        $collector->collectForSite($site);
        $collector->collectForSite($site);

        $refreshes = Http::recorded(fn (HttpRequest $request) => ($request['grant_type'] ?? null) === 'refresh_token');
        $this->assertCount(1, $refreshes);
        $this->assertSame('error', AdSenseOAuthConnection::sole()->status);
    }
}
