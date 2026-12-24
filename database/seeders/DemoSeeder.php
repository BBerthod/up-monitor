<?php

namespace Database\Seeders;

use App\Enums\CheckStatus;
use App\Enums\IncidentCause;
use App\Enums\IncidentSeverity;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Enums\KpiSource;
use App\Enums\MonitorType;
use App\Models\Insight;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\SearchEngineUpdate;
use App\Models\SerpResult;
use App\Models\SerpSnapshot;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Site;
use App\Models\StatusPage;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Models\TrackedKeywordDaily;
use App\Models\UrlBacklinkSnapshot;
use App\Models\UrlCruxSnapshot;
use App\Models\UrlIndexState;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Fills a local environment with a realistic portfolio so the UI can be
 * developed and reviewed against non-empty screens.
 *
 * Local only — refuses to run outside the local environment.
 */
class DemoSeeder extends Seeder
{
    /**
     * Sites mirroring a small multi-site portfolio.
     *
     * `probe` is the URL live checks hit. The scheduler runs against these for
     * real, so they point at reachable hosts — otherwise every demo monitor
     * flips DOWN within a minute of seeding. `charlie` is deliberately
     * unreachable so DOWN states and incidents stay reviewable.
     */
    private const SITES = [
        ['alias' => 'alpha', 'domain' => 'alpha.example.com', 'locale' => 'fr', 'probe' => 'https://example.com'],
        ['alias' => 'bravo', 'domain' => 'bravo.example.com', 'locale' => 'fr', 'probe' => 'https://example.org'],
        ['alias' => 'charlie', 'domain' => 'charlie.example.org', 'locale' => 'en', 'probe' => 'https://offline.invalid'],
        ['alias' => 'delta', 'domain' => 'delta.example.net', 'locale' => 'de', 'probe' => 'https://example.net'],
    ];

    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->error('DemoSeeder only runs in the local environment.');

            return;
        }

        $user = User::query()->orderBy('id')->first();

        if (! $user) {
            $this->call(AdminSeeder::class);
            $user = User::query()->orderBy('id')->firstOrFail();
        }

        $team = Team::findOrFail($user->team_id);

        $server = Server::query()->firstWhere(['team_id' => $team->id, 'name' => 'hetzner-demo'])
            ?? Server::factory()->for($team)->create(['name' => 'hetzner-demo']);

        $this->seedServerMetrics($server);

        foreach (self::SITES as $index => $definition) {
            $site = Site::query()->firstWhere(['team_id' => $team->id, 'alias' => $definition['alias']])
                ?? Site::factory()->for($team)->create([
                    'alias' => $definition['alias'],
                    'primary_domain' => $definition['domain'],
                    'domains' => [$definition['domain']],
                    'primary_locale' => $definition['locale'],
                    'server_id' => $server->id,
                ]);

            $this->seedMonitors($team, $site, $index, $definition['probe']);

            if ($index === 2) {
                $this->seedDownMonitor($team, $site);
            }
            $this->seedInsights($team, $site, $index);
            $this->seedKpiHistory($site, $index);
            if ($index === 0) {
                $this->seedKeywordTracking($site, $user);
            }
        }

        $this->seedStatusPage($team);

        $this->command?->info('Demo portfolio seeded: '.count(self::SITES).' sites.');
    }

    /** Deterministic rolling aggregates for every family plotted by SiteController::show. */
    private function seedKpiHistory(Site $site, int $index): void
    {
        $metrics = [
            [KpiSource::GSC, 'clicks_28d', 28, 12000, 80, null],
            [KpiSource::GA4, 'users_28d', 28, 18000, 110, null],
            [KpiSource::GA4, 'engagement_rate_28d', 28, 62, 0.05, null],
            [KpiSource::ADSENSE, 'earnings_28d', 28, 420, 2, 'USD'],
            [KpiSource::AMAZON, 'earnings_30d', 30, 680, 3, 'EUR'],
        ];

        foreach (range(0, 89) as $day) {
            $capturedAt = today()->subDays(89 - $day);
            // Smooth weekly variation and a gradual trend, scaled per demo site.
            $wave = sin(($day + $index) * 2 * M_PI / 7);
            foreach ($metrics as [$source, $metric, $period, $base, $growth, $currency]) {
                $value = $metric === 'engagement_rate_28d'
                    ? $base + $day * $growth + $wave * 2 - $index * 2.5
                    : ($base + $day * $growth + $wave * $base * 0.025) * (1 - $index * 0.18);
                KpiSnapshot::updateOrCreate([
                    'site_id' => $site->id,
                    'site' => $site->primary_domain,
                    'source' => $source,
                    'metric' => $metric,
                    'captured_at' => $capturedAt,
                ], [
                    'value' => round($value, in_array($metric, ['clicks_28d', 'users_28d'], true) ? 0 : 4),
                    'period_days' => $period,
                    'meta' => array_filter(['demo' => true, 'currency' => $currency]),
                ]);
            }
        }
    }

    /** Synthetic SEO fixtures; 60 rows deliberately exercise the second page of 50. */
    private function seedKeywordTracking(Site $site, User $user): void
    {
        if ($site->trackedKeywords()->exists()) {
            return;
        }

        $topics = ['suivi seo', 'audit technique', 'position google', 'analyse trafic', 'liens entrants', 'indexation'];
        for ($i = 0; $i < 60; $i++) {
            $market = $i % 2 === 0 ? 'fr' : 'en';
            $position = $i > 2 && $i % 7 === 0 ? null : ($i % 20) + 1;
            $url = 'https://'.$site->primary_domain.'/'.$market.'/guide-'.($i % 6);
            $keyword = TrackedKeyword::create([
                'site_id' => $site->id, 'market' => $market,
                'keyword' => $topics[$i % count($topics)].' démonstration '.($i + 1),
                'location_code' => $market === 'fr' ? 2250 : 2840,
                'language_code' => $market, 'gsc_country' => $market === 'fr' ? 'fra' : 'usa',
                'source' => 'manual', 'is_target' => $i % 3 === 0, 'target_url' => $url,
                'tier' => $i >= 58 ? 'paused' : ['daily', 'weekly', 'monthly'][$i % 3],
                'active' => true, 'last_position' => $position, 'last_checked_at' => now()->subHours($i + 1),
            ]);
            $snapshot = SerpSnapshot::create([
                'tracked_keyword_id' => $keyword->id, 'checked_at' => $keyword->last_checked_at,
                'depth' => 20, 'position' => $position,
                'our_url' => $position === null ? null : ($i < 3 ? $url.'/alternative' : $url),
                'target_matched' => $i < 3 ? false : ($position !== null ? true : null),
                'features' => $i % 3 !== 0 ? ['ai_overview', 'people_also_ask'] : ['people_also_ask'],
                'has_ai_overview' => $i % 3 !== 0, 'ai_overview_cites_us' => $i % 3 !== 0 ? $i % 3 === 1 : null,
            ]);
            foreach (['concurrent-demo.example', 'guide-demo.example'] as $rank => $domain) {
                SerpResult::create([
                    'serp_snapshot_id' => $snapshot->id, 'rank_absolute' => $rank + 1,
                    'rank_group' => $rank + 1, 'type' => 'organic', 'domain' => $domain,
                    'url' => 'https://'.$domain.'/guide', 'title' => 'Demo result', 'is_ours' => false,
                ]);
            }
            for ($day = 1; $day <= 9; $day++) {
                TrackedKeywordDaily::create([
                    'tracked_keyword_id' => $keyword->id, 'day' => today()->subDays($day),
                    'clicks' => ($i + $day) % 30, 'impressions' => 200 + $i * 10,
                    'ctr' => 0.05, 'position' => ($position ?? 35) + $day / 10, 'page' => $url,
                ]);
            }
        }

        $site->seoBrief()->firstOrCreate([], [
            'audience' => 'Demo data: editorial website managers.',
            'money_pages' => [['url' => 'https://'.$site->primary_domain.'/fr/guide-0', 'note' => 'Main demo guide']],
            'focus_topics' => ['Rank tracking', 'Indexation'],
            'notes_markdown' => '## To complete'."\n".'Define editorial priorities.',
            'updated_by' => $user->id,
        ]);
        foreach ([false, true] as $ongoing) {
            SearchEngineUpdate::firstOrCreate(['engine' => 'google', 'external_id' => $ongoing ? 'demo-ongoing' : 'demo-finished'], [
                'name' => $ongoing ? 'Fictional ongoing update (demo)' : 'Fictional completed update (demo)',
                'kind' => 'ranking', 'service' => 'search',
                'started_at' => now()->subDays($ongoing ? 3 : 20),
                'ended_at' => $ongoing ? null : now()->subDays(14),
                'source_url' => null,
            ]);
        }
        for ($i = 0; $i < 6; $i++) {
            $url = 'https://'.$site->primary_domain.'/'.($i % 2 === 0 ? 'fr' : 'en').'/guide-'.$i;
            $identity = ['site_id' => $site->id, 'url' => $url, 'url_hash' => hash('sha256', $url)];
            foreach ([7, 1] as $age) {
                UrlIndexState::create([...$identity, 'verdict' => $i % 2 === 0 ? 'PASS' : 'NEUTRAL', 'last_crawl_at' => now()->subDays($age + 1), 'inspected_at' => now()->subDays($age)]);
                UrlCruxSnapshot::create([...$identity, 'form_factor' => 'PHONE', 'has_data' => $i !== 2, 'lcp_ms' => $i === 2 ? null : 1800 + $i * 300, 'inp_ms' => $i === 2 ? null : 120 + $i * 30, 'cls' => $i === 2 ? null : 0.04, 'captured_at' => now()->subDays($age)]);
                UrlBacklinkSnapshot::create([...$identity, 'link_count' => 20 + $i * 12 - $age, 'sample' => [], 'captured_at' => now()->subDays($age)]);
            }
        }
    }

    /** One HTTPS monitor per site plus a ping monitor, with 7 days of checks. */
    private function seedMonitors(Team $team, Site $site, int $index, string $probe): void
    {
        if (Monitor::query()->where('site_id', $site->id)->exists()) {
            return;
        }

        $monitor = Monitor::factory()->for($team)->create([
            'site_id' => $site->id,
            'name' => $site->alias.' — homepage',
            'type' => MonitorType::HTTP,
            'url' => $probe,
        ]);

        // The third site is deliberately degraded so DOWN states are reviewable.
        $this->seedChecks($monitor, degraded: $index === 2);
    }

    /** The public status page the end-to-end suite visits (slug `demo-status`). */
    private function seedStatusPage(Team $team): void
    {
        $page = StatusPage::query()->firstOrCreate(
            ['team_id' => $team->id, 'slug' => 'demo-status'],
            ['name' => 'Demo status', 'description' => 'Current status of the demo services.', 'is_active' => true, 'theme' => 'auto'],
        );

        $page->monitors()->syncWithoutDetaching(Monitor::query()->where('team_id', $team->id)->pluck('id')->all());
    }

    /**
     * A monitor that is down right now, with an open incident, so the DOWN
     * screens and their end-to-end test do not depend on the scheduler.
     */
    private function seedDownMonitor(Team $team, Site $site): void
    {
        if (Monitor::query()->where('site_id', $site->id)->where('name', $site->alias.' — api')->exists()) {
            return;
        }

        $monitor = Monitor::factory()->for($team)->create([
            'site_id' => $site->id,
            'name' => $site->alias.' — api',
            'type' => MonitorType::HTTP,
            'url' => 'https://api.offline.invalid',
        ]);

        $rows = [];
        foreach (range(0, 5) as $step) {
            $isDown = $step >= 3;
            $rows[] = [
                'monitor_id' => $monitor->id,
                'status' => ($isDown ? CheckStatus::DOWN : CheckStatus::UP)->value,
                'response_time_ms' => $isDown ? 0 : 180 + $step * 10,
                'status_code' => $isDown ? 503 : 200,
                'error_message' => $isDown ? 'Connection timed out' : null,
                'checked_at' => now()->subMinutes((5 - $step) * 10),
            ];
        }
        MonitorCheck::insert($rows);

        MonitorIncident::create([
            'monitor_id' => $monitor->id,
            'started_at' => now()->subMinutes(20),
            'cause' => IncidentCause::TIMEOUT,
            'severity' => IncidentSeverity::MAJOR,
        ]);
    }

    /** 7 days of checks at 30-minute resolution. */
    private function seedChecks(Monitor $monitor, bool $degraded): void
    {
        $rows = [];
        $cursor = now()->subDays(7);
        $baseline = fake()->numberBetween(120, 400);

        while ($cursor->lessThan(now())) {
            $isDown = $degraded && $cursor->greaterThan(now()->subHours(6)) && $cursor->lessThan(now()->subHours(4));

            $rows[] = [
                'monitor_id' => $monitor->id,
                'status' => ($isDown ? CheckStatus::DOWN : CheckStatus::UP)->value,
                'response_time_ms' => $isDown ? 0 : $baseline + fake()->numberBetween(-60, 240),
                'status_code' => $isDown ? 503 : 200,
                'error_message' => $isDown ? 'Connection timed out' : null,
                'checked_at' => $cursor->copy(),
            ];

            $cursor->addMinutes(30);
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            MonitorCheck::insert($chunk);
        }
    }

    /** A spread of insight types and severities so every filter has results. */
    private function seedInsights(Team $team, Site $site, int $index): void
    {
        if (Insight::query()->where('site', $site->primary_domain)->exists()) {
            return;
        }

        $severities = [InsightSeverity::CRITICAL, InsightSeverity::WARNING, InsightSeverity::INFO];
        $types = [InsightType::cases()[$index % count(InsightType::cases())], InsightType::cases()[($index + 1) % count(InsightType::cases())]];

        foreach ($types as $offset => $type) {
            Insight::factory()->for($team)->create([
                'site' => $site->primary_domain,
                'site_id' => $site->id,
                'type' => $type->value,
                'severity' => $severities[($index + $offset) % count($severities)]->value,
                'title' => ucfirst($type->value).' detected on '.$site->alias,
                'impact_score' => fake()->randomFloat(2, 20, 95),
                'detected_at' => now()->subHours(fake()->numberBetween(1, 72)),
                'acknowledged_at' => null,
            ]);
        }
    }

    /** 24 hours of server metrics at 5-minute resolution. */
    private function seedServerMetrics(Server $server): void
    {
        if (ServerMetric::query()->where('server_id', $server->id)->exists()) {
            return;
        }

        $rows = [];
        $cursor = now()->subDay();

        while ($cursor->lessThan(now())) {
            $rows[] = [
                'server_id' => $server->id,
                'cpu_percent' => fake()->randomFloat(2, 5, 65),
                'ram_percent' => fake()->randomFloat(2, 35, 80),
                'disk_percent' => fake()->randomFloat(2, 40, 62),
                'load_avg_1' => fake()->randomFloat(2, 0.2, 4),
                'load_avg_5' => fake()->randomFloat(2, 0.2, 3.5),
                'load_avg_15' => fake()->randomFloat(2, 0.2, 3),
                'ram_used_mb' => 24_000,
                'ram_total_mb' => 64_000,
                'disk_used_gb' => 210,
                'disk_total_gb' => 400,
                'captured_at' => $cursor->copy(),
                'created_at' => $cursor->copy(),
            ];

            $cursor->addMinutes(5);
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            ServerMetric::insert($chunk);
        }
    }
}
