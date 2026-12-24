<?php

namespace Tests\Feature\Services;

use App\Models\KpiSnapshot;
use App\Models\Site;
use App\Models\Team;
use App\Services\KpiCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * position_28d is the site-level position Search Console reports for the window
 * (impression-weighted by GSC), not a mean over a filtered query pool.
 */
class KpiCollectorGscPositionTest extends TestCase
{
    use RefreshDatabase;

    private KpiCollector $collector;

    protected function setUp(): void
    {
        parent::setUp();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (! $key) {
            $this->markTestSkipped('openssl_pkey_new unavailable in this environment.');
        }
        openssl_pkey_export($key, $pem);

        config([
            'services.google.client_email' => 'test@example.iam.gserviceaccount.com',
            'services.google.private_key' => $pem,
        ]);

        $this->collector = app(KpiCollector::class);
    }

    /**
     * @param  array<string, mixed>  $aggregateRow
     * @param  list<array<string, mixed>>  $queryRows  the per-query breakdown (second request)
     */
    private function collect(string $domain, array $aggregateRow, array $queryRows = []): void
    {
        $site = Site::factory()->for(Team::factory()->create())->create([
            'primary_domain' => $domain,
            'domains' => [$domain],
            'gsc_property' => 'sc-domain:'.$domain,
            'ga4_property' => null,
            'bing_url' => null,
            'is_active' => true,
        ]);

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
            'www.googleapis.com/webmasters/*' => Http::sequence()
                ->push(['rows' => [$aggregateRow]], 200)
                ->push(['rows' => $queryRows], 200),
            '*' => Http::response([], 200),
        ]);

        $this->collector->collectForSite($site);
    }

    private function position(string $domain, string $metric = 'position_28d'): ?KpiSnapshot
    {
        return KpiSnapshot::where('site', $domain)
            ->where('source', 'gsc')
            ->where('metric', $metric)
            ->latest('captured_at')
            ->first();
    }

    /**
     * 513 impressions, GSC position 22.06 (the astranto case): the stored value is
     * that position, not a mean over the queries that happen to have a click or 10
     * impressions (which gave 8.19 there).
     */
    public function test_position_is_the_gsc_site_position_of_the_window(): void
    {
        $this->collect('weighted.example.com', ['clicks' => 4, 'impressions' => 513, 'ctr' => 0.0078, 'position' => 22.0613]);

        $snapshot = $this->position('weighted.example.com');

        $this->assertNotNull($snapshot);
        $this->assertEqualsWithDelta(22.06, (float) $snapshot->value, 0.001);
        $this->assertSame('gsc_aggregate', $snapshot->meta['position_source']);
        $this->assertEqualsWithDelta(513, (float) $snapshot->meta['impressions_considered'], 0.001);
    }

    /**
     * Same window, same aggregate (513 impressions, GSC position 22.06), and a query
     * breakdown where only a few queries are engaged: the site position stays GSC's,
     * the cleaned position is the weighted mean over the engaged queries only.
     */
    public function test_cleaned_position_is_stored_apart_and_does_not_replace_the_site_position(): void
    {
        $this->collect(
            'both.example.com',
            ['clicks' => 4, 'impressions' => 513, 'ctr' => 0.0078, 'position' => 22.06],
            [
                ['keys' => ['brand'], 'clicks' => 4, 'impressions' => 40, 'ctr' => 0.1, 'position' => 2.0],
                ['keys' => ['product'], 'clicks' => 0, 'impressions' => 60, 'ctr' => 0, 'position' => 14.0],
                ['keys' => ['tail-1'], 'clicks' => 0, 'impressions' => 5, 'ctr' => 0, 'position' => 70.0],
            ],
        );

        $this->assertEqualsWithDelta(22.06, (float) $this->position('both.example.com')->value, 0.001);

        $clean = $this->position('both.example.com', 'position_clean_28d');

        $this->assertNotNull($clean);
        // (2 x 40 + 14 x 60) / 100 = 9.2: the tail query (5 impressions, no click) is left out.
        $this->assertEqualsWithDelta(9.2, (float) $clean->value, 0.001);
        $this->assertSame('weighted_filtered', $clean->meta['position_source']);
    }

    public function test_the_site_position_is_never_averaged_over_the_queries(): void
    {
        $this->collect(
            'simple.example.com',
            ['clicks' => 10, 'impressions' => 1000, 'ctr' => 0.01, 'position' => 12.5],
            [
                ['keys' => ['a'], 'clicks' => 10, 'impressions' => 900, 'ctr' => 0.01, 'position' => 2.0],
                ['keys' => ['b'], 'clicks' => 0, 'impressions' => 100, 'ctr' => 0, 'position' => 90.0],
            ],
        );

        // Simple mean of the queries: 46; weighted by impressions: 10.8; neither is GSC's figure.
        $this->assertEqualsWithDelta(12.5, (float) $this->position('simple.example.com')->value, 0.001);
    }

    public function test_window_without_impressions_stores_no_position(): void
    {
        $this->collect('empty.example.com', ['clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0]);

        $this->assertNull($this->position('empty.example.com'));
        $this->assertNull($this->position('empty.example.com', 'position_clean_28d'));
        $this->assertNotNull(KpiSnapshot::where('site', 'empty.example.com')->where('metric', 'impressions_28d')->first());
    }

    public function test_other_aggregate_metrics_are_stored_verbatim(): void
    {
        $this->collect('metrics.example.com', ['clicks' => 500, 'impressions' => 20000, 'ctr' => 0.025, 'position' => 8.0]);

        $value = fn (string $metric): float => (float) KpiSnapshot::where('site', 'metrics.example.com')
            ->where('source', 'gsc')->where('metric', $metric)->value('value');

        $this->assertEqualsWithDelta(20000, $value('impressions_28d'), 0.01);
        $this->assertEqualsWithDelta(500, $value('clicks_28d'), 0.01);
        $this->assertEqualsWithDelta(2.5, $value('ctr_28d'), 0.01);
        $this->assertEqualsWithDelta(8.0, $value('position_28d'), 0.01);
    }
}
