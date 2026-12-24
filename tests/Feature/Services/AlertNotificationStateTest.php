<?php

namespace Tests\Feature\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Enums\KpiSource;
use App\Enums\MonitorType;
use App\Models\Insight;
use App\Models\KeywordMetric;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorLighthouseScore;
use App\Models\PageMetric;
use App\Models\Site;
use App\Models\Team;
use App\Services\ContentDecayService;
use App\Services\DomainExpiryService;
use App\Services\KeywordTrendService;
use App\Services\PerfRegressionDetector;
use App\Services\SitemapHealthService;
use App\Services\SslExpiryDetector;
use App\Services\TrendAlertDeduplicator;
use App\Services\WhatChangedService;
use App\Services\ZombiePageService;
use App\Support\UrlSafetyValidator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * An unchanged finding must be alerted once: every detector runs twice with a
 * notification in between, and the notification date must survive.
 */
class AlertNotificationStateTest extends TestCase
{
    use RefreshDatabase;

    /** Sitemap URLs served by the fake, and the status of everything else. */
    private array $pages = [];

    private int $sitemapStatus = 200;

    private int $pageStatus = 200;

    private ?Carbon $domainExpiresAt = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 03:30:00'));
        UrlSafetyValidator::setResolver(fn (string $host, int $type): array => $type === DNS_A ? [['ip' => '8.8.8.8']] : []);
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        parent::tearDown();
    }

    public function test_zombie_pages(): void
    {
        $site = $this->site();
        $this->pageMetric('https://example.com/anchor', 10, 500, 45);
        $this->pages = array_map(fn (int $i): string => "https://example.com/z{$i}", range(1, 6));
        $this->fakeSitemap();

        (new ZombiePageService)->detectForSite($site);
        $first = $this->notify(InsightType::ZOMBIE_PAGE);

        $this->travel(1)->days();
        $this->pages[] = 'https://example.com/z7';
        (new ZombiePageService)->detectForSite($site);
        $second = $this->assertKept($first, InsightType::ZOMBIE_PAGE);
        $this->assertSame(7, $second->payload['zombie_count']);

        // A passing sitemap failure says nothing: the finding stays as it is.
        $this->sitemapStatus = 503;
        (new ZombiePageService)->detectForSite($site);
        $this->assertSame(7, $this->assertKept($first, InsightType::ZOMBIE_PAGE)->payload['zombie_count']);

        $this->sitemapStatus = 200;
        $this->pages = ['https://example.com/anchor'];
        (new ZombiePageService)->detectForSite($site);
        $this->assertNull($this->open(InsightType::ZOMBIE_PAGE));
    }

    public function test_perf_regression(): void
    {
        $monitor = $this->monitor();
        foreach ([90, 90, 90, 72, 72] as $i => $score) {
            $this->score($monitor, $score, 5 - $i);
        }
        $detector = app(PerfRegressionDetector::class);

        $detector->detectForMonitor($monitor);
        $first = $this->notify(InsightType::PERF_REGRESSION);
        $this->assertSame(InsightSeverity::WARNING, $first->severity);

        $this->travel(1)->days();
        $this->score($monitor, 71, 0);
        $detector->detectForMonitor($monitor);
        $this->assertKept($first, InsightType::PERF_REGRESSION);

        foreach ([40, 40] as $score) {
            $this->travel(1)->days();
            $this->score($monitor, $score, 0);
        }
        $detector->detectForMonitor($monitor);
        $escalated = $this->open(InsightType::PERF_REGRESSION);
        $this->assertSame($first->id, $escalated->id);
        $this->assertSame(InsightSeverity::CRITICAL, $escalated->severity);
        $this->assertNull($escalated->notified_at);

        foreach ([90, 90] as $score) {
            $this->travel(1)->days();
            $this->score($monitor, $score, 0);
        }
        $detector->detectForMonitor($monitor);
        $this->assertNull($this->open(InsightType::PERF_REGRESSION));
    }

    public function test_keyword_cannibalisation_survives_a_change_of_query_list(): void
    {
        $monitor = $this->monitor();
        $service = app(KeywordTrendService::class);

        $this->splitQueries(['tent', 'stove']);
        $service->detectForMonitor($monitor);
        $first = $this->notify(InsightType::KEYWORD_CANNIBALISATION);

        $this->travel(1)->days();
        $this->splitQueries(['tent', 'lamp', 'rope']);
        $service->detectForMonitor($monitor);
        $second = $this->assertKept($first, InsightType::KEYWORD_CANNIBALISATION);
        $this->assertCount(3, $second->payload['findings']);

        $this->travel(1)->days();
        $this->keyword('tent', '/a', 4);
        $service->detectForMonitor($monitor);
        $this->assertNull($this->open(InsightType::KEYWORD_CANNIBALISATION));
    }

    public function test_weekly_change_keeps_its_notification_until_it_disappears(): void
    {
        $team = $this->monitor()->team->load('monitors');
        $service = app(WhatChangedService::class);
        $this->week(KpiSource::GA4, 'users_28d', 100, 100);
        $this->week(KpiSource::GSC, 'clicks_28d', 1200, 600);

        $service->forTeam($team);
        $first = $this->notify(InsightType::TRAFFIC_CHANGE);

        $this->travel(1)->days();
        $this->week(KpiSource::GSC, 'clicks_28d', 1200, 500);
        $service->forTeam($team);
        $this->assertSame(
            $first->notified_at->timestamp,
            $this->open(InsightType::TRAFFIC_CHANGE)->notified_at?->timestamp,
        );

        $this->week(KpiSource::GSC, 'clicks_28d', 600, 600);
        $service->forTeam($team);
        $this->assertNull($this->open(InsightType::TRAFFIC_CHANGE));
    }

    public function test_weekly_change_is_sent_when_it_first_becomes_a_warning_and_not_at_each_swing(): void
    {
        $team = $this->monitor()->team->load('monitors');
        $service = app(WhatChangedService::class);
        // A bot-like engagement rate files the decline as INFO, which is never sent.
        $this->week(KpiSource::GA4, 'users_28d', 1200, 600);
        $run = function (int $engagement) use ($service, $team): Insight {
            $this->week(KpiSource::GA4, 'engagement_rate_28d', $engagement, $engagement);
            $service->forTeam($team);

            return $this->open(InsightType::TRAFFIC_CHANGE);
        };

        $this->assertSame(InsightSeverity::INFO, $run(5)->severity);

        $warning = $run(60);
        $this->assertSame(InsightSeverity::WARNING, $warning->severity);
        $this->assertNull($warning->notified_at);
        $sent = $this->notify(InsightType::TRAFFIC_CHANGE)->notified_at->timestamp;

        $this->assertSame(InsightSeverity::INFO, $run(5)->severity);
        $this->assertSame(InsightSeverity::WARNING, $run(60)->severity);
        $this->assertSame($sent, $this->open(InsightType::TRAFFIC_CHANGE)->notified_at?->timestamp);
    }

    public function test_weekly_change_recreated_stays_marked_as_a_duplicate(): void
    {
        $team = $this->monitor()->team->load('monitors');
        $service = app(WhatChangedService::class);
        $this->week(KpiSource::GA4, 'users_28d', 100, 100);
        $this->week(KpiSource::GSC, 'clicks_28d', 1200, 600);
        $service->forTeam($team);
        $row = $this->notify(InsightType::TRAFFIC_CHANGE);
        $row->update(['payload' => [...$row->payload, TrendAlertDeduplicator::DUPLICATE_KEY => 'insight:1']]);

        $service->forTeam($team);

        $recreated = $this->open(InsightType::TRAFFIC_CHANGE);
        $this->assertNotSame($row->id, $recreated->id);
        $this->assertSame('insight:1', $recreated->payload[TrendAlertDeduplicator::DUPLICATE_KEY] ?? null);
    }

    public function test_domain_expiry_alerts_once_per_threshold(): void
    {
        $site = $this->site();
        $this->fakeRdap();
        $this->domainExpiresAt = now()->addDays(20);
        $service = new DomainExpiryService;

        $service->detectForSite($site);
        $warning = $this->notify(InsightType::DOMAIN_EXPIRY);

        $this->travel(1)->days();
        $service->detectForSite($site);
        $this->assertKept($warning, InsightType::DOMAIN_EXPIRY);

        $this->travel(13)->days();
        $service->detectForSite($site);
        $critical = $this->open(InsightType::DOMAIN_EXPIRY);
        $this->assertSame('critical_7d', $critical->payload['threshold']);
        $this->assertNull($critical->notified_at);
        $this->assertTrue($critical->detected_at->equalTo($warning->detected_at));

        $this->domainExpiresAt = now()->addYear();
        $service->detectForSite($site);
        $this->assertNull($this->open(InsightType::DOMAIN_EXPIRY));
    }

    public function test_domain_expiring_today_is_not_expired_before_the_instant(): void
    {
        $site = $this->site();
        $this->fakeRdap();
        $this->domainExpiresAt = Carbon::parse('2026-12-10 18:00:00');
        $service = new DomainExpiryService;

        $service->detectForSite($site);
        $today = $this->notify(InsightType::DOMAIN_EXPIRY);
        $this->assertSame('Domain example.com expires today', $today->title);
        $this->assertSame(InsightSeverity::CRITICAL, $today->severity);
        $this->assertSame('critical_7d', $today->payload['threshold']);

        $this->travelTo(Carbon::parse('2026-12-10 18:00:01'));
        $service->detectForSite($site);
        $expired = $this->open(InsightType::DOMAIN_EXPIRY);
        $this->assertSame('Domain example.com has EXPIRED', $expired->title);
        $this->assertSame('expired', $expired->payload['threshold']);
        $this->assertNull($expired->notified_at);

        $expired->update(['notified_at' => now()]);
        $this->travel(1)->days();
        $service->detectForSite($site);
        $this->assertKept($expired->fresh(), InsightType::DOMAIN_EXPIRY);
    }

    public function test_sitemap_health(): void
    {
        $site = $this->site();
        $this->pages = ['https://example.com/a', 'https://example.com/b'];
        $this->pageStatus = 301;
        $this->fakeSitemap();

        (new SitemapHealthService)->detectForSite($site);
        $first = $this->notify(InsightType::SITEMAP_HEALTH);
        $this->assertSame(InsightSeverity::WARNING, $first->severity);

        $this->travel(1)->days();
        (new SitemapHealthService)->detectForSite($site);
        $this->assertKept($first, InsightType::SITEMAP_HEALTH);

        $this->sitemapStatus = 503;
        (new SitemapHealthService)->detectForSite($site);
        $outage = $this->open(InsightType::SITEMAP_HEALTH);
        $this->assertSame(InsightSeverity::CRITICAL, $outage->severity);
        $this->assertNull($outage->notified_at);

        $this->sitemapStatus = 200;
        $this->pageStatus = 200;
        (new SitemapHealthService)->detectForSite($site);
        $this->assertNull($this->open(InsightType::SITEMAP_HEALTH));
    }

    public function test_ssl_expiry(): void
    {
        $monitor = $this->monitor();
        $detector = app(SslExpiryDetector::class);
        $expiresAt = now()->addDays(10);
        $this->certificate($monitor, $expiresAt);

        $detector->detectForMonitor($monitor);
        $first = $this->notify(InsightType::SSL_EXPIRY);

        $this->travel(1)->days();
        $detector->detectForMonitor($monitor);
        $this->assertKept($first, InsightType::SSL_EXPIRY);

        $this->travel(7)->days();
        $detector->detectForMonitor($monitor);
        $critical = $this->open(InsightType::SSL_EXPIRY);
        $this->assertSame(InsightSeverity::CRITICAL, $critical->severity);
        $this->assertNull($critical->notified_at);
        $critical->update(['notified_at' => now()]);

        $this->travel(3)->days();
        $detector->detectForMonitor($monitor);
        $this->assertNull($this->open(InsightType::SSL_EXPIRY)->notified_at, 'An expired certificate is a new alert.');

        // Renewed: the row goes, so that the next expiry is alerted again.
        $this->certificate($monitor, now()->addDays(90));
        $detector->detectForMonitor($monitor);
        $this->assertNull($this->open(InsightType::SSL_EXPIRY));
    }

    public function test_content_decay(): void
    {
        $monitor = $this->monitor();
        $this->pageMetric('/a', 200, 5000, 60);
        $this->pageMetric('/a', 80, 3000, 0);
        $service = app(ContentDecayService::class);

        $service->detectForMonitor($monitor);
        $first = $this->notify(InsightType::CONTENT_DECAY);

        $this->travel(1)->days();
        $this->pageMetric('/b', 200, 5000, 60);
        $this->pageMetric('/b', 80, 3000, 0);
        $this->assertSame(2, $service->detectForMonitor($monitor));
        $kept = Insight::withoutGlobalScopes()->find($first->id);
        $this->assertSame($first->notified_at->timestamp, $kept?->notified_at?->timestamp);
        $this->assertSame(2, Insight::withoutGlobalScopes()->count());

        PageMetric::query()->update(['clicks' => 200, 'impressions' => 5000]);
        $service->detectForMonitor($monitor);
        $this->assertSame(0, Insight::withoutGlobalScopes()->count());
    }

    private function site(): Site
    {
        return Site::factory()->create([
            'team_id' => Team::factory()->create()->id,
            'primary_domain' => 'example.com',
            'domains' => ['example.com'],
            'sitemap_path' => '/sitemap.xml',
            'is_active' => true,
        ]);
    }

    private function monitor(): Monitor
    {
        return Monitor::factory()->create([
            'team_id' => Team::factory()->create()->id,
            'type' => MonitorType::HTTP->value,
            'url' => 'https://example.com',
        ]);
    }

    private function open(InsightType $type): ?Insight
    {
        return Insight::withoutGlobalScopes()->where('type', $type->value)->whereNull('acknowledged_at')->first();
    }

    private function notify(InsightType $type): Insight
    {
        $insight = $this->open($type);
        $this->assertNotNull($insight);
        $insight->update(['notified_at' => now()]);

        return $insight->fresh();
    }

    private function assertKept(Insight $before, InsightType $type): Insight
    {
        $after = $this->open($type);
        $this->assertSame($before->id, $after?->id);
        $this->assertSame($before->notified_at->timestamp, $after->notified_at?->timestamp);
        $this->assertTrue($before->detected_at->equalTo($after->detected_at));

        return $after;
    }

    private function fakeSitemap(): void
    {
        Http::fake(function ($request) {
            if (! str_ends_with($request->url(), '/sitemap.xml')) {
                return Http::response('', $this->pageStatus);
            }

            $body = implode('', array_map(
                fn (string $url): string => '<url><loc>'.$url.// Older than the zombie window, recent enough for the sitemap freshness rule.
                '</loc><lastmod>2026-10-01</lastmod></url>',
                $this->pages,
            ));

            return Http::response('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.$body.'</urlset>', $this->sitemapStatus);
        });
    }

    private function fakeRdap(): void
    {
        Http::fake(fn ($request) => str_contains($request->url(), 'data.iana.org')
            ? Http::response(['services' => [[['com'], ['https://rdap.example.com/']]]])
            : Http::response(['events' => [['eventAction' => 'expiration', 'eventDate' => $this->domainExpiresAt->toIso8601String()]]]));
    }

    private function pageMetric(string $page, int $clicks, int $impressions, int $daysAgo): void
    {
        PageMetric::factory()->create([
            'site' => 'example.com', 'page' => $page, 'clicks' => $clicks, 'impressions' => $impressions,
            'ctr' => round($clicks / $impressions * 100, 4), 'position' => 8.0,
            'captured_at' => now()->subDays($daysAgo),
        ]);
    }

    private function score(Monitor $monitor, int $performance, int $daysAgo): void
    {
        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id, 'performance' => $performance, 'lcp' => 2000, 'cls' => 0.05,
            'scored_at' => now()->subDays($daysAgo),
        ]);
    }

    private function keyword(string $query, string $path, float $position): void
    {
        KeywordMetric::create([
            'site' => 'example.com', 'query' => $query, 'page' => 'https://example.com'.$path,
            'clicks' => 10, 'impressions' => 300, 'ctr' => 3.33, 'position' => $position, 'captured_at' => now(),
        ]);
    }

    /** One capture where each query is shared by two pages. */
    private function splitQueries(array $queries): void
    {
        foreach ($queries as $query) {
            $this->keyword($query, '/a', 8);
            $this->keyword($query, '/b', 9);
        }
    }

    private function week(KpiSource $source, string $metric, float $previous, float $current): void
    {
        KpiSnapshot::where(['site' => 'example.com', 'metric' => $metric])->delete();

        foreach ([[$current, 2], [$previous, 10]] as [$value, $daysAgo]) {
            KpiSnapshot::create([
                'site' => 'example.com', 'source' => $source->value, 'metric' => $metric,
                'value' => $value, 'period_days' => 28, 'captured_at' => now()->subDays($daysAgo),
            ]);
        }
    }

    private function certificate(Monitor $monitor, Carbon $expiresAt): void
    {
        MonitorCheck::factory()->create([
            'monitor_id' => $monitor->id, 'ssl_expires_at' => $expiresAt, 'checked_at' => now(), 'status' => 'up',
        ]);
    }
}
