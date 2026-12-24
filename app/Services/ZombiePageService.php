<?php

namespace App\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Enums\SearchEngine;
use App\Models\BingPageStat;
use App\Models\Insight;
use App\Models\PageMetric;
use App\Models\SearchSeenPage;
use App\Models\Site;
use App\Support\PageUrlKey;
use App\Support\SafeHttp;
use App\Support\SitemapChildSelector;
use App\Support\UrlSafetyValidator;
use Illuminate\Support\Facades\Log;

/**
 * Finds published pages that search has never seen.
 *
 * WHY CONTENT DECAY CANNOT FIND THESE
 * ───────────────────────────────────
 * ContentDecayService compares a page against its own past and skips anything
 * whose baseline is zero — deliberately, since a page going from 0 to 5 clicks
 * is noise rather than decay. The consequence is that a page which has NEVER
 * had traffic is invisible to it by construction: there is nothing to compare.
 *
 * So the pages that get attention are the ones that used to work. The ones that
 * never worked at all — written, published, indexed or not, and silently
 * generating nothing — are exactly the ones nobody hears about. On sites with
 * hundreds of product pages that is where the wasted effort accumulates.
 *
 * HOW THEY ARE FOUND
 * ──────────────────
 * The sitemap is the site's own claim about what it publishes; page_metrics is
 * what Search Console reports. A URL present in the first and absent from the
 * second, over a window long enough to rule out a page that is merely new, is a
 * zombie.
 *
 * WHY THE ABSENCE IS TRUSTWORTHY
 * ──────────────────────────────
 * "Seen" is the union of two stores. page_metrics holds pages above the
 * content-decay impressions floor; search_seen_pages holds every page the
 * page-only GSC request returned, with at least one impression and no floor.
 * Reading page_metrics alone would call a page with 10 impressions a zombie,
 * because it sits below that floor, so the second store exists to close that
 * gap. Absence from both means Google returned no impression for the page over
 * the window, which is the literal definition of "search has never seen it".
 *
 * The history guard still uses page_metrics only: it asks how long tracking has
 * been running, and page_metrics is the longer-lived series.
 *
 * Bing counts too. A page Google ignores can still earn Bing clicks, and a
 * noindex decided on Google alone would throw that traffic away. When Up holds
 * Bing per-page weeks for the site (bing_page_stats) inside the window, a page
 * with at least one Bing impression there is seen as well, and `engines_checked`
 * says which engines were read.
 *
 * NOT AN ERROR, NOT URGENT
 * ────────────────────────
 * A zombie page is wasted effort, not lost revenue: nothing is broken and no
 * money stops. It is reported as a single WARNING listing the worst offenders,
 * never per page — a hundred separate insights would bury everything else in
 * the inbox to say one thing.
 */
class ZombiePageService
{
    private const USER_AGENT = 'Up-Monitor/1.0 (+https://github.com/BBerthod/up-monitor)';

    public function __construct(
        private readonly InsightFindingSynchronizer $synchronizer = new InsightFindingSynchronizer,
    ) {}

    /**
     * Detect zombie pages for a site and keep at most one open insight.
     *
     * @return int Number of insights now reflecting a finding (0 or 1).
     */
    public function detectForSite(Site $site): int
    {
        $selection = $this->select($site);

        // A sitemap that cannot be read right now says nothing about the pages:
        // deleting the finding would send it again as new on the next run.
        if ($selection['status'] === 'sitemap_unavailable') {
            return 0;
        }

        $finding = $selection['status'] === 'ok' ? $this->finding($site, $selection) : null;

        // One finding per site: constant key, content updated in place.
        return $this->synchronizer->sync(
            Insight::openUnacknowledgedOfType(InsightType::ZOMBIE_PAGE, fn ($query) => $query
                ->where('team_id', $site->team_id)
                ->where('site_id', $site->id))
                ->oldest('detected_at'),
            $finding === null ? [] : [$finding],
            fn (Insight $insight): array => ['zombie_pages'],
        );
    }

    /**
     * @param  array<string, mixed>  $selection  An `ok` result of select().
     * @return array{type: InsightType, keys: list<string>, attributes: array<string, mixed>}|null
     */
    private function finding(Site $site, array $selection): ?array
    {
        ['published' => $published, 'zombies' => $zombies, 'window_days' => $minHistoryDays, 'engines_checked' => $engines] = $selection;

        if ($zombies === []) {
            Log::info('ZombiePageService: every published page has visibility', [
                'site_id' => $site->id,
                'published' => count($published),
            ]);

            return null;
        }

        if (! $this->meetsReportingFloors(count($zombies), count($published))) {
            return null;
        }

        $ratio = count($zombies) / count($published);

        $sample = array_slice($zombies, 0, (int) config('monitoring.zombie_pages.sample_size', 10));

        $attributes = [
            'team_id' => $site->team_id,
            'site' => $site->primary_domain,
            'site_id' => $site->id,
            'monitor_id' => null,
            'type' => InsightType::ZOMBIE_PAGE->value,
            // Never CRITICAL: nothing is broken and no revenue stops. This is
            // effort that produced nothing, which is worth a look and never a
            // page in the middle of the night.
            'severity' => InsightSeverity::WARNING->value,
            'title' => sprintf(
                '%d of %d published pages on %s have no search visibility',
                count($zombies),
                count($published),
                $site->primary_domain,
            ),
            'payload' => [
                'zombie_count' => count($zombies),
                'published_count' => count($published),
                'ratio' => round($ratio, 3),
                'window_days' => $minHistoryDays,
                'engines_checked' => $engines,
                'sample' => $sample,
            ],
            // Scale on the share of the site affected: half a catalogue earning
            // nothing is a different problem from a handful of stragglers.
            'impact_score' => round(min(100, $ratio * 100), 2),
            'detected_at' => now(),
        ];

        Log::warning('ZombiePageService: zombie pages detected', [
            'site_id' => $site->id,
            'zombies' => count($zombies),
            'published' => count($published),
        ]);

        return ['type' => InsightType::ZOMBIE_PAGE, 'keys' => ['zombie_pages'], 'attributes' => $attributes];
    }

    /**
     * The published pages search has not seen over the window, before any
     * reporting floor. Shared by the insight and the API so both apply one
     * criterion. Any status other than `ok` means the site cannot be judged.
     *
     * @return array{status: string, published: list<string>, zombies: list<string>, window_days: int, engines_checked: list<string>}
     */
    public function select(Site $site): array
    {
        $minHistoryDays = (int) config('monitoring.zombie_pages.min_history_days', 30);
        $none = ['published' => [], 'zombies' => [], 'window_days' => $minHistoryDays, 'engines_checked' => []];
        $sitemapUrl = $this->sitemapUrl($site);

        if ($sitemapUrl === null) {
            return ['status' => 'no_sitemap'] + $none;
        }

        // A site whose tracking only started last week cannot distinguish a
        // zombie from a page that has not had time to rank yet.
        $oldestSnapshot = PageMetric::where('site', $site->primary_domain)->min('captured_at');

        // abs(): diffInDays() is SIGNED, so a snapshot 45 days in the past
        // returns -45, which is below any positive threshold and would reject
        // every site forever. This exact trap is documented elsewhere in Up.
        $historyDays = $oldestSnapshot === null
            ? 0
            : (int) abs(now()->diffInDays($oldestSnapshot));

        if ($oldestSnapshot === null || $historyDays < $minHistoryDays) {
            Log::info('ZombiePageService: not enough history yet', [
                'site_id' => $site->id,
                'history_days' => $historyDays,
                'min_history_days' => $minHistoryDays,
            ]);

            return ['status' => 'insufficient_history'] + $none;
        }

        $lastmods = [];
        $budget = null;
        $published = $this->sitemapUrls($sitemapUrl, 0, $budget, $lastmods);

        if ($published === []) {
            return ['status' => 'sitemap_unavailable'] + $none;
        }

        // Programmatic catalogues: de-indexation there is a known state, not a
        // finding per site.
        if (count($published) > (int) config('monitoring.zombie_pages.max_published', 1000)) {
            return ['status' => 'too_many_pages'] + $none;
        }

        // Every page GSC has reported on at any point in the window. Using the
        // whole window rather than the latest run matters: a page that ranked
        // last month and dropped out is content decay's business, not ours.
        //
        // Two sources, because page_metrics alone cannot say "seen": it holds
        // only pages above the content-decay impressions floor. search_seen_pages
        // has no floor, so a page with 10 impressions counts as seen there.
        $seen = PageMetric::where('site', $site->primary_domain)
            ->where('captured_at', '>=', now()->subDays($minHistoryDays))
            ->distinct()
            ->pluck('page')
            ->merge(
                SearchSeenPage::where('site', $site->primary_domain)
                    ->where('last_seen_at', '>=', now()->subDays($minHistoryDays))
                    ->pluck('page'),
            )
            ->map(fn (string $page): string => PageUrlKey::normalise($page))
            ->flip();

        // Bing per-page weeks inside the window. Weekly rows are dated by Bing;
        // a week dated inside the window counts. Hashes of the normalised URL,
        // as stored by BingPageStatsCollector.
        $bingWeeks = BingPageStat::where('site_id', $site->id)
            ->where('week', '>=', now()->subDays($minHistoryDays)->toDateString());
        $hasBing = (clone $bingWeeks)->exists();
        $bingSeen = $hasBing
            ? (clone $bingWeeks)->where('impressions', '>', 0)->distinct()->pluck('page_hash')->flip()
            : collect();

        $zombies = [];

        foreach ($published as $url) {
            // A recent sitemap update has not had a full observation window yet.
            // Keep it in published_count, but do not call it a zombie.
            $lastmod = $lastmods[$url] ?? null;
            if ($lastmod !== null) {
                try {
                    if (\Illuminate\Support\Carbon::parse($lastmod)->gt(now()->subDays($minHistoryDays))) {
                        continue;
                    }
                } catch (\Throwable) {
                    // Invalid metadata gives no evidence that the page is new.
                }
            }

            if (! $seen->has(PageUrlKey::normalise($url)) && ! $bingSeen->has(PageUrlKey::hash($url))) {
                $zombies[] = $url;
            }
        }

        return [
            'status' => 'ok',
            'published' => $published,
            'lastmods' => $lastmods,
            'zombies' => $zombies,
            'window_days' => $minHistoryDays,
            'engines_checked' => $hasBing
                ? [SearchEngine::GOOGLE->value, SearchEngine::BING->value]
                : [SearchEngine::GOOGLE->value],
        ];
    }

    /**
     * Both floors must be cleared. Ratio alone would fire on a three-page site
     * with one quiet page; count alone would fire on a large site where the same
     * absolute number is a rounding error.
     */
    public function meetsReportingFloors(int $zombieCount, int $publishedCount): bool
    {
        return $publishedCount > 0
            && $zombieCount / $publishedCount >= (float) config('monitoring.zombie_pages.min_ratio', 0.5)
            && $zombieCount >= (int) config('monitoring.zombie_pages.min_count', 5);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Absolute sitemap URL for this site, or null when none is configured.
     */
    private function sitemapUrl(Site $site): ?string
    {
        $path = $site->sitemap_path;

        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        $path = trim($path);

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        $domain = $site->resolvedPrimaryDomain();

        return $domain === ''
            ? null
            : 'https://'.rtrim($domain, '/').'/'.ltrim($path, '/');
    }

    /**
     * Collect page URLs from a sitemap, following index files one level.
     *
     * @return array<int, string>
     */
    private function sitemapUrls(string $sitemapUrl, int $depth = 0, ?int &$budget = null, array &$lastmods = []): array
    {
        if ($depth > 2 || ! UrlSafetyValidator::isSafe($sitemapUrl)) {
            return [];
        }

        try {
            $response = SafeHttp::client()->timeout(30)
                ->connectTimeout(10)
                ->withHeaders(['User-Agent' => self::USER_AGENT])
                ->get($sitemapUrl);

            if (! $response->successful()) {
                return [];
            }

            libxml_use_internal_errors(true);
            $xml = simplexml_load_string($response->body(), 'SimpleXMLElement', LIBXML_NONET);

            if ($xml === false) {
                return [];
            }

            $xml->registerXPathNamespace('sm', 'http://www.sitemaps.org/schemas/sitemap/0.9');

            $children = $xml->xpath('//sm:sitemap/sm:loc') ?: $xml->xpath('//sitemap/loc') ?: [];

            if (! empty($children)) {
                $urls = [];
                $budget ??= (int) config('monitoring.zombie_pages.max_child_sitemaps', 1000);
                $childUrls = SitemapChildSelector::select($children, $budget);

                foreach ($childUrls as $childUrl) {
                    if ($budget <= 0) {
                        break;
                    }

                    if (! UrlSafetyValidator::isSafe($childUrl)) {
                        continue;
                    }

                    $budget--;
                    $urls = array_merge($urls, $this->sitemapUrls($childUrl, $depth + 1, $budget, $lastmods));
                }

                return $urls;
            }

            $entries = $xml->xpath('//sm:url') ?: $xml->xpath('//url') ?: [];
            foreach ($entries as $entry) {
                $fields = $entry->children('http://www.sitemaps.org/schemas/sitemap/0.9');
                if (! isset($fields->loc)) {
                    $fields = $entry;
                }
                $url = trim((string) $fields->loc);
                $lastmod = trim((string) $fields->lastmod);
                if ($url !== '') {
                    if ($lastmod !== '' || ! array_key_exists($url, $lastmods)) {
                        $lastmods[$url] = $lastmod === '' ? null : $lastmod;
                    }
                }
            }

            $locs = $xml->xpath('//sm:url/sm:loc') ?: $xml->xpath('//url/loc') ?: [];

            return array_values(array_filter(array_map(
                static fn ($loc): string => trim((string) $loc),
                $locs,
            )));
        } catch (\Throwable $e) {
            Log::warning('ZombiePageService: sitemap fetch failed', [
                'url' => $sitemapUrl,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }
}
