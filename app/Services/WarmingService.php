<?php

namespace App\Services;

use App\DTOs\WarmUrlResult;
use App\Enums\WarmSiteMode;
use App\Models\WarmSite;
use App\Support\SafeHttp;
use App\Support\UrlSafetyValidator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WarmingService
{
    /** Headers that must never be forwarded to target servers during cache warming. */
    public const BLOCKED_HEADERS = [
        'host',
        'cookie',
        'content-length',
        'transfer-encoding',
        'connection',
        'x-forwarded-for',
        'x-real-ip',
        'origin',
        'referer',
    ];

    /**
     * Resolve the list of URLs to warm for a given site.
     *
     * In SITEMAP mode the sitemap XML is fetched with an early budget cap so
     * we stop downloading child sitemaps as soon as we have enough candidate
     * URLs. Rotation is preserved: child sitemaps and leaf URLs are both
     * shuffled before selection, ensuring every URL has a chance to be warmed
     * over successive runs even though we never download the full sitemap tree.
     *
     * Before the sitemap rotation, SITEMAP mode first selects "priority pages":
     * pages of the site with Search Console clicks (latest snapshot of the
     * last 14 days, clicks > 0), sorted by clicks descending, up to max_urls.
     * They go through the same safety/domain filters. When they fill max_urls
     * the sitemap is not downloaded at all; otherwise the remaining slots are
     * filled by the rotation described above (priority URLs excluded). Output
     * order: priority pages first, then the rotation. Without page_metrics
     * data the behaviour is the pure rotation.
     *
     * In URLS mode the manually-configured array is used directly.
     *
     * URLs are deduplicated, filtered for safety (no private IPs / cloud
     * metadata addresses), domain-filtered, and finally clamped to max_urls
     * (only the rotation part is shuffled and truncated).
     * Because dedup/filter may reduce the count below max_urls, parsing fetches
     * up to 2× max_urls (capped at 500) to leave headroom for those filters.
     *
     * @return string[]
     */
    public function resolveUrls(WarmSite $site): array
    {
        $priority = [];

        if ($site->mode === WarmSiteMode::SITEMAP) {
            $priority = $this->applyUrlFilters($this->priorityPages($site), $site->domain);
            $priority = array_slice($priority, 0, $site->max_urls);

            // Priority pages already fill the budget: no need to download the sitemap.
            if (count($priority) >= $site->max_urls) {
                return $priority;
            }

            // Fetch with a 2× over-budget so that dedup/filter/domain-filter
            // still leave us with ≈ max_urls candidates after trimming.
            // Hard ceiling of 500 avoids downloading an unreasonably large set.
            $fetchLimit = min(max($site->max_urls, $site->max_urls * 2), 500);
            $urls = $this->parseSitemap((string) $site->resolved_sitemap_url, limit: $fetchLimit);
        } else {
            $urls = (array) ($site->urls ?? []);
        }

        $urls = $this->applyUrlFilters($urls, $site->domain);

        if ($priority !== []) {
            $taken = [];
            foreach ($priority as $url) {
                $taken[$this->normalizeUrl($url)] = true;
            }
            $urls = array_values(array_filter(
                $urls,
                fn (string $url): bool => ! isset($taken[$this->normalizeUrl($url)]),
            ));
        }

        // Final safety clamp — cheap on the small post-filter list. Only the
        // rotation part is shuffled and truncated: priority pages are never dropped.
        $slots = max($site->max_urls - count($priority), 0);
        if (count($urls) > $slots) {
            shuffle($urls);
            $urls = array_slice($urls, 0, $slots);
        }

        return array_values(array_merge($priority, $urls));
    }

    /**
     * Perform a single cache-warming GET request and return the result.
     *
     * The cache status is determined by inspecting response headers in
     * priority order: Cloudflare → Nginx → Varnish/CloudFront → age header.
     *
     * @param  array<string, string>  $customHeaders  Additional headers to send with the request.
     *                                                Dangerous headers (Host, Cookie, etc.) are filtered out.
     * @param  int  $timeoutSeconds  Per-request read timeout in seconds (min 5, max 60, default 10).
     */
    public function warmUrl(string $url, array $customHeaders = [], int $timeoutSeconds = 10): WarmUrlResult
    {
        $start = microtime(true);

        $safeCustomHeaders = [];
        foreach ($customHeaders as $key => $value) {
            if (! in_array(strtolower($key), self::BLOCKED_HEADERS, true)) {
                $safeCustomHeaders[$key] = $value;
            }
        }

        try {
            $response = SafeHttp::client()->timeout($timeoutSeconds)
                ->connectTimeout(5)
                ->withoutVerifying()
                ->maxRedirects(3)
                ->withHeaders(array_merge([
                    'User-Agent' => 'Up-Monitor/1.0 (+https://github.com/BBerthod/up-monitor)',
                    'Cache-Control' => 'max-age=0',
                ], $safeCustomHeaders))
                ->get($url);

            $responseTimeMs = (int) ((microtime(true) - $start) * 1000);

            $headers = [];
            foreach ($response->headers() as $name => $values) {
                $headers[strtolower($name)] = implode(', ', (array) $values);
            }

            $cacheStatus = $this->detectCacheStatus($headers);

            return new WarmUrlResult(
                url: $url,
                statusCode: $response->status(),
                cacheStatus: $cacheStatus,
                responseTimeMs: $responseTimeMs,
            );
        } catch (ConnectionException $e) {
            $responseTimeMs = (int) ((microtime(true) - $start) * 1000);

            return new WarmUrlResult(
                url: $url,
                statusCode: 0,
                cacheStatus: 'unknown',
                responseTimeMs: $responseTimeMs,
                errorMessage: $e->getMessage(),
            );
        } catch (\Throwable $e) {
            $responseTimeMs = (int) ((microtime(true) - $start) * 1000);

            Log::warning('WarmingService: unexpected error warming URL', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return new WarmUrlResult(
                url: $url,
                statusCode: 0,
                cacheStatus: 'unknown',
                responseTimeMs: $responseTimeMs,
                errorMessage: $e->getMessage(),
            );
        }
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Dedup, SSRF-safety and domain filters shared by every URL source.
     *
     * @param  string[]  $urls
     * @return string[]
     */
    private function applyUrlFilters(array $urls, string $domain): array
    {
        $urls = $this->deduplicateUrls($urls);
        $urls = $this->filterSafeUrls($urls);

        return $this->filterByDomain($urls, $domain);
    }

    /**
     * Pages of the site that receive traffic, most-clicked first.
     *
     * Takes the most recent snapshot of each page among those captured in the
     * last 14 days (one DISTINCT ON pass, PostgreSQL), keeps clicks > 0 and
     * returns at most max_urls absolute URLs. Empty when no data exists.
     *
     * @return string[]
     */
    private function priorityPages(WarmSite $site): array
    {
        return $this->priorityPagesQuery($site)->pluck('page')->all();
    }

    private function priorityPagesQuery(WarmSite $site): \Illuminate\Database\Query\Builder
    {
        $latest = DB::table('page_metrics')
            ->selectRaw('DISTINCT ON (page) page, clicks, captured_at')
            ->where('site', $site->domain)
            ->where('captured_at', '>=', now()->subDays(14))
            ->orderBy('page')
            ->orderByDesc('captured_at');

        return DB::query()
            ->fromSub($latest, 'latest')
            ->where('clicks', '>', 0)
            ->orderByDesc('clicks')
            ->orderBy('page')
            ->limit($site->max_urls);
    }

    /**
     * Fetch and parse a sitemap XML document, returning at most $limit <loc> values.
     *
     * Supports both flat sitemaps (<urlset>) and sitemap index files
     * (<sitemapindex>) which reference child sitemaps. Recursion is limited
     * to a maximum depth of 2 to prevent infinite loops or abuse.
     *
     * Budget propagation + rotation strategy:
     *   - For sitemap INDEX files: the list of child <loc> entries is shuffled
     *     before recursion begins, so different children are visited on each run
     *     (rotation across runs). Children are then processed one by one and
     *     recursion stops as soon as the accumulated count reaches $limit.
     *   - For leaf (<urlset>) files: URLs are shuffled and at most the remaining
     *     budget is returned.
     *
     * This means we never download more child sitemaps than necessary to fill
     * the requested budget, avoiding the original behaviour of downloading the
     * entire sitemap tree (e.g. 20 child sitemaps / 91 k URLs) just to keep 50.
     *
     * The maxChildSitemaps = 10 hard cap and the count > 10 000 safety cap are
     * retained as backstops in case the budget check is not reached first.
     *
     * The sitemap fetch uses a 30 s timeout (up from 15 s) with one automatic
     * retry to tolerate sites whose sitemap-index files are slow on a cold cache
     * (measured 10-20 s) but near-instant on the second hit.
     *
     * @param  int  $limit  Maximum number of URLs to return (budget).
     * @return string[]
     */
    private function parseSitemap(string $sitemapUrl, int $depth = 0, int $limit = 500): array
    {
        if ($depth > 2) {
            Log::warning('WarmingService: sitemap recursion depth exceeded', ['url' => $sitemapUrl, 'depth' => $depth]);

            return [];
        }

        if (! UrlSafetyValidator::isSafe($sitemapUrl)) {
            Log::warning('WarmingService: sitemap URL blocked by SSRF guard', ['url' => $sitemapUrl]);

            return [];
        }

        try {
            $response = SafeHttp::client()->timeout(30)
                ->connectTimeout(5)
                // One retry on connection/timeout/5xx to tolerate cold-cache
                // sitemaps. throw:false keeps 4xx as a normal response (handled
                // by the successful() check below) instead of an exception, and
                // the when-callback avoids wasting a retry on 4xx and on an
                // unsafe target refused by SafeHttp.
                ->retry(2, 1000, throw: false, when: function (\Throwable $e): bool {
                    return $e instanceof \Illuminate\Http\Client\ConnectionException
                        && ! SafeHttp::isRefusal($e);
                })
                ->withoutVerifying()
                ->withHeaders([
                    'User-Agent' => 'Up-Monitor/1.0 (+https://github.com/BBerthod/up-monitor)',
                ])
                ->get($sitemapUrl);

            if (! $response->successful()) {
                Log::warning('WarmingService: sitemap fetch returned non-2xx', [
                    'url' => $sitemapUrl,
                    'status' => $response->status(),
                ]);

                return [];
            }

            $body = $response->body();

            libxml_use_internal_errors(true);
            $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);

            if ($xml === false) {
                Log::warning('WarmingService: failed to parse sitemap XML', [
                    'url' => $sitemapUrl,
                ]);

                return [];
            }

            $xml->registerXPathNamespace('sm', 'http://www.sitemaps.org/schemas/sitemap/0.9');

            // Check if this is a sitemap index (contains <sitemap> elements).
            $sitemapLocs = $xml->xpath('//sm:sitemap/sm:loc') ?: $xml->xpath('//sitemap/loc') ?: [];

            if (! empty($sitemapLocs)) {
                // Skip image sitemaps entirely — we warm HTML pages, not images.
                // Image sitemaps (e.g. sitemap-images-de.xml, sitemap-image-fr.xml)
                // can account for the vast majority of URLs in a site's sitemap
                // tree (80 k+ on some sites) and are never useful for cache warming.
                $sitemapLocs = array_filter($sitemapLocs, function ($loc): bool {
                    $url = strtolower(trim((string) $loc));

                    return ! str_contains($url, 'sitemap-image') && ! str_contains($url, '-images-');
                });

                // Shuffle child list so different children are visited each run
                // (rotation across successive warming cycles).
                shuffle($sitemapLocs);

                // Hard cap on number of children to avoid runaway timeouts
                // (each child fetch can take up to 15 s).
                $maxChildSitemaps = 10;
                $sitemapLocs = array_slice($sitemapLocs, 0, $maxChildSitemaps);

                $allUrls = [];
                foreach ($sitemapLocs as $childLoc) {
                    // Stop recursing as soon as the budget is reached — this is
                    // the primary mechanism that prevents downloading the full
                    // sitemap tree when only a small number of URLs is needed.
                    if (count($allUrls) >= $limit) {
                        break;
                    }

                    $remaining = $limit - count($allUrls);
                    $childUrl = trim((string) $childLoc);
                    $childUrls = $this->parseSitemap($childUrl, $depth + 1, $remaining);
                    $allUrls = array_merge($allUrls, $childUrls);

                    // Safety cap to avoid memory issues (backstop, rarely hit now).
                    if (count($allUrls) > 10000) {
                        Log::info('WarmingService: sitemap index URL cap reached', ['url' => $sitemapUrl, 'count' => count($allUrls)]);
                        break;
                    }
                }

                return $allUrls;
            }

            // Leaf sitemap (<urlset>): shuffle for rotation then return at most
            // the remaining budget so we never over-collect at the leaf level.
            $elements = $xml->xpath('//sm:url/sm:loc') ?: $xml->xpath('//url/loc') ?: [];
            $urls = array_map(fn ($el) => trim((string) $el), $elements);
            shuffle($urls);

            return array_slice($urls, 0, $limit);
        } catch (\Throwable $e) {
            Log::warning('WarmingService: exception during sitemap parsing', [
                'url' => $sitemapUrl,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Determine the cache status from a normalised (lowercase key) header map.
     *
     * Priority order:
     *   1. cf-cache-status  (Cloudflare)
     *   2. x-cache-status   (Nginx)
     *   3. x-cache          (Varnish / CloudFront)
     *   4. age              (generic CDN/proxy)
     *
     * Returns 'hit', 'miss' (cold cache, the warm fills it) or 'bypass'
     * (explicit signal that the page is not cacheable: warming is useless),
     * or 'unknown' when no recognised cache header is present.
     */
    private function detectCacheStatus(array $headers): string
    {
        // Cloudflare
        if (isset($headers['cf-cache-status'])) {
            $value = strtoupper(trim($headers['cf-cache-status']));

            return match (true) {
                in_array($value, ['HIT', 'STALE', 'REVALIDATED', 'UPDATING'], true) => 'hit',
                in_array($value, ['MISS', 'EXPIRED'], true) => 'miss',
                default => 'bypass', // DYNAMIC, BYPASS, anything else: page is not cacheable
            };
        }

        // Nginx proxy_cache_status
        if (isset($headers['x-cache-status'])) {
            $value = strtoupper(trim($headers['x-cache-status']));

            if ($value === 'BYPASS') {
                return 'bypass';
            }

            return $value === 'HIT' ? 'hit' : 'miss';
        }

        // Varnish / CloudFront / generic x-cache
        if (isset($headers['x-cache'])) {
            $value = strtolower($headers['x-cache']);

            if (str_contains($value, 'bypass')) {
                return 'bypass';
            }

            return str_contains($value, 'hit') ? 'hit' : 'miss';
        }

        // age > 0 means a cached response was served
        if (isset($headers['age']) && (int) $headers['age'] > 0) {
            return 'hit';
        }

        // No recognised cache header: unknown (the site may sit behind a cache
        // that exposes none), so it must not be reported as a bypass.
        return 'unknown';
    }

    /**
     * Deduplicate a URL list by normalised form.
     *
     * Normalisation: lowercase scheme + host (strip leading "www."), lowercase
     * path with trailing slash removed, preserve query string as-is.
     *
     * @param  string[]  $urls
     * @return string[]
     */
    private function deduplicateUrls(array $urls): array
    {
        $seen = [];
        $result = [];

        foreach ($urls as $url) {
            $normalised = $this->normalizeUrl($url);
            if ($normalised === null) {
                continue;
            }

            if (! isset($seen[$normalised])) {
                $seen[$normalised] = true;
                $result[] = $url;
            }
        }

        return $result;
    }

    /**
     * Produce a normalised string for deduplication purposes.
     * Returns null if the URL cannot be parsed.
     */
    private function normalizeUrl(string $url): ?string
    {
        $parts = parse_url(trim($url));

        if ($parts === false || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? 'https');
        $host = strtolower(preg_replace('/^www\./', '', $parts['host']));
        $path = rtrim($parts['path'] ?? '/', '/') ?: '/';
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return "{$scheme}://{$host}{$path}{$query}";
    }

    /**
     * Remove URLs that resolve to private/loopback/link-local addresses to
     * prevent SSRF attacks.
     *
     * We only perform IP-based filtering: if the host is an IP literal we
     * check it directly. If the host is a domain name we do NOT perform DNS
     * resolution (to avoid failures with synthetic/fake domains in tests and
     * to keep this method fast in production — network-level egress filtering
     * is the defence-in-depth layer for domain-based SSRF).
     *
     * @param  string[]  $urls
     * @return string[]
     */
    /**
     * Keep only URLs whose host matches the warm site's domain.
     *
     * Sitemap indexes (e.g. example-shop) may reference child sitemaps from other
     * subdomains (fr.example-shop.com inside us.example-shop.com/sitemap.xml).
     * Without this filter, warming would hit the wrong locale.
     *
     * @param  string[]  $urls
     * @return string[]
     */
    private function filterByDomain(array $urls, string $domain): array
    {
        $domain = strtolower(trim($domain));

        if ($domain === '') {
            return $urls;
        }

        return array_values(array_filter($urls, function (string $url) use ($domain): bool {
            $host = strtolower(parse_url($url, PHP_URL_HOST) ?? '');

            return $host === $domain || $host === 'www.'.$domain;
        }));
    }

    private function filterSafeUrls(array $urls): array
    {
        return array_values(array_filter($urls, fn (string $url): bool => UrlSafetyValidator::isSafe($url)));
    }
}
