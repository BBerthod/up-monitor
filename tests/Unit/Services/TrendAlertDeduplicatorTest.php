<?php

namespace Tests\Unit\Services;

use App\Models\Insight;
use App\Services\TrendAlertDeduplicator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Which declines are the same event (database part: SeoAlertServiceTest, KpiRegressionDetectorTest). */
class TrendAlertDeduplicatorTest extends TestCase
{
    #[DataProvider('metrics')]
    public function test_family_of_a_metric(?string $source, ?string $metric, ?string $family): void
    {
        $this->assertSame($family, TrendAlertDeduplicator::family($source, $metric));
    }

    /** @return list<array{?string, ?string, ?string}> */
    public static function metrics(): array
    {
        return [
            ['gsc', 'clicks_28d', 'google'],
            ['gsc', 'impressions_28d', 'google'],
            ['gsc', 'ctr_28d', 'google'],
            ['gsc', 'position_28d', 'google'],
            ['bing', 'bing_clicks_28d', 'bing'],
            ['bing', 'bing_impressions_28d', 'bing'],
            ['bing', 'bing_ctr_28d', 'bing'],
            ['ga4', 'users_28d', 'audience'],
            ['ga4', 'sessions_28d', 'audience'],
            ['ga4', 'pageviews_28d', 'audience'],
            ['ga4', 'engagement_rate_28d', null],
            ['ttfb', 'ttfb_p50_ms', null],
            ['adsense', 'revenue_28d', null],
            ['amazon', 'clicks_28d', null],
            ['gsc', null, null],
            [null, null, null],
        ];
    }

    /** @param  array<string, mixed>|null  $payload */
    #[DataProvider('insights')]
    public function test_family_of_an_insight(string $type, ?array $payload, ?string $family): void
    {
        $this->assertSame($family, TrendAlertDeduplicator::insightFamily(new Insight(['type' => $type, 'payload' => $payload])));
    }

    /** @return array<string, array{string, array<string, mixed>|null, ?string}> */
    public static function insights(): array
    {
        $clicks = ['metric' => 'clicks_28d', 'source' => 'gsc', 'direction' => 'decline'];

        return [
            'clicks decline' => ['traffic_change', $clicks, 'google'],
            'position decline' => ['position_change', ['metric' => 'position_28d'] + $clicks, 'google'],
            'ctr decline' => ['ctr_change', ['metric' => 'ctr_28d'] + $clicks, 'google'],
            'users decline' => ['traffic_change', ['metric' => 'users_28d', 'source' => 'ga4'] + $clicks, 'audience'],
            'implausible users rise' => ['traffic_change', ['metric' => 'users_28d', 'source' => 'ga4', 'direction' => 'improvement'], null],
            'broken ga4 tag' => ['traffic_change', ['gsc_clicks' => 40, 'ga4_users' => 0], null],
            'other type' => ['revenue_at_risk', $clicks, null],
            'monitor clicks drop' => ['monitor_finding', ['code' => 'gsc_clicks_drop'], 'google'],
            'monitor impressions drop' => ['monitor_finding', ['code' => 'gsc_impressions_drop'], 'google'],
            'other monitor finding' => ['monitor_finding', ['code' => 'image_sitemap'], null],
            'monitor finding without a code' => ['monitor_finding', [], null],
            'no payload' => ['traffic_change', null, null],
        ];
    }
}
