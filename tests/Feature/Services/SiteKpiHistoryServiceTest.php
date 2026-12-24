<?php

namespace Tests\Feature\Services;

use App\Enums\KpiSource;
use App\Models\KpiSnapshot;
use App\Models\Site;
use App\Models\Team;
use App\Services\SiteKpiHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteKpiHistoryServiceTest extends TestCase
{
    use RefreshDatabase;

    private function site(string $primaryDomain = 'www.example.com'): Site
    {
        return Site::factory()->create([
            'team_id' => Team::factory()->create()->id,
            'primary_domain' => $primaryDomain,
            'domains' => [$primaryDomain],
        ]);
    }

    private function snap(?Site $owner, string $host, KpiSource $source, string $metric, float $value, $at, int $period = 28, ?array $meta = null): KpiSnapshot
    {
        return KpiSnapshot::factory()->create([
            'site' => $host,
            'site_id' => $owner?->id,
            'source' => $source->value,
            'metric' => $metric,
            'value' => $value,
            'period_days' => $period,
            'captured_at' => $at,
            'meta' => $meta,
        ]);
    }

    private function service(): SiteKpiHistoryService
    {
        return app(SiteKpiHistoryService::class);
    }

    public function test_reads_both_hostname_key_shapes(): void
    {
        $site = $this->site('www.example.com');

        // GSC is written without the www., AdSense with the raw primary_domain.
        $this->snap($site, 'example.com', KpiSource::GSC, 'clicks_28d', 100, now()->subDay());
        $this->snap($site, 'www.example.com', KpiSource::ADSENSE, 'earnings_28d', 12.5, now()->subDay(), 28, ['currency' => 'EUR']);

        $keys = array_column($this->service()->history($site, 30)['series'], 'key');

        $this->assertSame(['adsense.earnings_28d', 'gsc.clicks_28d'], $keys);
    }

    public function test_keeps_the_latest_value_of_each_day(): void
    {
        $site = $this->site('example.com');
        $day = now()->subDays(3)->startOfDay();

        $this->snap($site, 'example.com', KpiSource::GSC, 'clicks_28d', 10, $day->copy()->addHours(3));
        $this->snap($site, 'example.com', KpiSource::GSC, 'clicks_28d', 20, $day->copy()->addHours(15));
        $this->snap($site, 'example.com', KpiSource::GSC, 'clicks_28d', 30, now()->subDay());

        $series = $this->service()->history($site, 30)['series'][0];

        $this->assertSame(28, $series['period_days']);
        $this->assertCount(2, $series['points']);
        $this->assertSame(['date' => $day->toDateString(), 'value' => 20.0], $series['points'][0]);
        $this->assertSame(30.0, $series['points'][1]['value']);
        $this->assertLessThan($series['points'][1]['date'], $series['points'][0]['date']);
    }

    public function test_days_bounds_the_window(): void
    {
        $site = $this->site('example.com');

        $this->snap($site, 'example.com', KpiSource::GSC, 'clicks_28d', 1, now()->subDays(40));
        $this->snap($site, 'example.com', KpiSource::GSC, 'clicks_28d', 2, now()->subDays(5));

        $this->assertCount(1, $this->service()->history($site, 30)['series'][0]['points']);
        $this->assertCount(2, $this->service()->history($site, 60)['series'][0]['points']);
        $this->assertSame(30, $this->service()->history($site, 30)['days']);
    }

    public function test_metrics_filter_exact_keys_and_wildcards(): void
    {
        $site = $this->site('example.com');

        $this->snap($site, 'example.com', KpiSource::GSC, 'clicks_28d', 1, now()->subDay());
        $this->snap($site, 'example.com', KpiSource::GSC, 'impressions_28d', 2, now()->subDay());
        $this->snap($site, 'example.com', KpiSource::AMAZON, 'earnings_30d', 3, now()->subDay(), 30);
        $this->snap($site, 'example.com', KpiSource::AMAZON, 'earnings_7d', 4, now()->subDay(), 7);
        $this->snap($site, 'example.com', KpiSource::AMAZON, 'orders_30d', 5, now()->subDay(), 30);

        $this->assertSame(['gsc.clicks_28d'], array_column($this->service()->history($site, 30, ['gsc.clicks_28d'])['series'], 'key'));
        $this->assertSame(
            ['amazon.earnings_30d', 'amazon.earnings_7d', 'gsc.clicks_28d'],
            array_column($this->service()->history($site, 30, ['gsc.clicks_28d', 'amazon.earnings_*d'])['series'], 'key'),
        );
        $this->assertSame([], $this->service()->history($site, 30, [])['series']);
        $this->assertCount(5, $this->service()->history($site, 30)['series']);
    }

    public function test_currency_comes_from_meta_and_keeps_last_known(): void
    {
        $site = $this->site('example.com');

        $this->snap($site, 'example.com', KpiSource::ADSENSE, 'earnings_28d', 1, now()->subDays(3), 28, ['currency' => 'EUR']);
        $this->snap($site, 'example.com', KpiSource::ADSENSE, 'earnings_28d', 2, now()->subDay(), 28, null);
        $this->snap($site, 'example.com', KpiSource::GSC, 'clicks_28d', 1, now()->subDay());

        $byKey = collect($this->service()->history($site, 30)['series'])->keyBy('key');

        $this->assertSame('EUR', $byKey['adsense.earnings_28d']['currency']);
        $this->assertNull($byKey['gsc.clicks_28d']['currency']);
    }

    public function test_hostname_declared_by_two_teams_serves_each_its_own_rows(): void
    {
        $mine = $this->site('www.example.com');
        $theirs = $this->site('example.com');
        $unrelated = $this->site('example.net');

        $this->snap($theirs, 'example.com', KpiSource::GSC, 'clicks_28d', 100, now()->subDay());
        $this->snap($unrelated, 'example.net', KpiSource::GSC, 'clicks_28d', 5, now()->subDay());

        $this->assertSame([], $this->service()->history($mine, 30)['series']);
        $this->assertSame([100.0], array_column($this->service()->history($theirs, 30)['series'][0]['points'], 'value'));
        $this->assertSame(['gsc.clicks_28d'], array_column($this->service()->history($unrelated, 30)['series'], 'key'));
    }

    public function test_hostname_listed_in_another_teams_domains_serves_only_its_owner(): void
    {
        $mine = $this->site('example.com');
        $theirs = Site::factory()->create([
            'team_id' => Team::factory()->create()->id,
            'primary_domain' => 'other.example.org',
            'domains' => ['other.example.org', 'example.com'],
        ]);

        $this->snap($theirs, 'example.com', KpiSource::GSC, 'clicks_28d', 100, now()->subDay());

        $this->assertSame([], $this->service()->history($mine, 30)['series']);
    }

    public function test_a_row_without_site_id_is_served_to_no_site(): void
    {
        $site = $this->site('example.com');

        $this->snap(null, 'example.com', KpiSource::GSC, 'clicks_28d', 100, now()->subDay());

        $this->assertSame([], $this->service()->history($site, 30)['series']);
    }

    public function test_another_site_never_appears(): void
    {
        $site = $this->site('example.com');
        $other = $this->site('example.org');

        $this->snap($other, 'example.org', KpiSource::GSC, 'clicks_28d', 99, now()->subDay());
        $this->snap($site, 'example.com', KpiSource::GA4, 'users_28d', 7, now()->subDay());

        $this->assertSame(['ga4.users_28d'], array_column($this->service()->history($site, 30)['series'], 'key'));
    }
}
