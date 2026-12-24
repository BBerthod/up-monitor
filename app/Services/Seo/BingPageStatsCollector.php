<?php

namespace App\Services\Seo;

use App\Models\BingPageStat;
use App\Models\Site;
use App\Services\KpiCollector;
use App\Support\PageUrlKey;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Collects Bing's per-page weekly figures (GetPageStats) into bing_page_stats.
 *
 * One call per site returns about six months of rows, one per page and per
 * week: `{Query: <page URL>, Date: "/Date(<ms>)/", Clicks, Impressions,
 * AvgClickPosition, AvgImpressionPosition}`, positions at -1 when there is
 * nothing to average. Every week is kept, so a page can be compared with itself
 * at the same season. The write is an upsert on (site, normalised page, week):
 * the next weekly call overlaps the previous one and overwrites it.
 *
 * Nothing here throws: a failing Bing call must not take a queue worker down.
 */
class BingPageStatsCollector
{
    private const UPSERT_CHUNK = 500;

    public function __construct(private readonly KpiCollector $kpiCollector) {}

    /** Rows written; 0 when Bing is not configured for the site, refused or failed. */
    public function collect(Site $site): int
    {
        $apiKey = config('services.bing.api_key');

        if (empty($apiKey) || empty($site->bing_url)) {
            return 0;
        }

        $apiSiteUrl = $this->kpiCollector->bingApiSiteUrl($site->bing_url);

        if ($apiSiteUrl === null) {
            Log::warning('BingPageStatsCollector: could not normalise bing_url', ['site_id' => $site->id]);

            return 0;
        }

        try {
            $response = Http::timeout(30)->get(KpiCollector::BING_API_BASE.'/GetPageStats', [
                'apikey' => $apiKey,
                'siteUrl' => $apiSiteUrl,
            ]);

            if (! $response->successful()) {
                Log::warning('BingPageStatsCollector: Bing API error', [
                    'site_id' => $site->id,
                    'status' => $response->status(),
                ]);

                return 0;
            }

            return $this->store($site, (array) ($response->json('d') ?? []));
        } catch (Throwable $e) {
            Log::warning('BingPageStatsCollector: read failed', ['site_id' => $site->id, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    /** @param  array<int, mixed>  $rows */
    private function store(Site $site, array $rows): int
    {
        // Merged by key first: www and trailing-slash variants of one page
        // share a key, and an upsert may not touch the same row twice.
        $merged = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $page = trim((string) ($row['Query'] ?? ''));

            if ($page === '' || ! preg_match('/\/Date\((\d+)/', (string) ($row['Date'] ?? ''), $m)) {
                continue;
            }

            $week = Carbon::createFromTimestampMsUTC((int) $m[1])->toDateString();
            $hash = PageUrlKey::hash($page);
            $key = $hash.'|'.$week;
            $clicks = max(0, (int) round((float) ($row['Clicks'] ?? 0)));
            $impressions = max(0, (int) round((float) ($row['Impressions'] ?? 0)));

            $merged[$key] ??= [
                'page' => $page,
                'page_hash' => $hash,
                'week' => $week,
                'clicks' => 0,
                'impressions' => 0,
                'click_weight' => 0.0,
                'impression_weight' => 0.0,
            ];

            $merged[$key]['clicks'] += $clicks;
            $merged[$key]['impressions'] += $impressions;
            $merged[$key]['click_weight'] += $this->weighted($row['AvgClickPosition'] ?? null, $clicks);
            $merged[$key]['impression_weight'] += $this->weighted($row['AvgImpressionPosition'] ?? null, $impressions);
        }

        if ($merged === []) {
            return 0;
        }

        $now = now();
        $payload = array_map(fn (array $row): array => [
            'site_id' => $site->id,
            'page' => $row['page'],
            'page_hash' => $row['page_hash'],
            'week' => $row['week'],
            'clicks' => $row['clicks'],
            'impressions' => $row['impressions'],
            // Position averages weighted by their own counts, so merged
            // variants give the figure Bing would give for the page.
            'avg_click_position' => $row['clicks'] > 0 && $row['click_weight'] > 0 ? round($row['click_weight'] / $row['clicks'], 2) : null,
            'avg_impression_position' => $row['impressions'] > 0 && $row['impression_weight'] > 0 ? round($row['impression_weight'] / $row['impressions'], 2) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ], array_values($merged));

        foreach (array_chunk($payload, self::UPSERT_CHUNK) as $chunk) {
            BingPageStat::upsert(
                $chunk,
                ['site_id', 'page_hash', 'week'],
                ['page', 'clicks', 'impressions', 'avg_click_position', 'avg_impression_position', 'updated_at'],
            );
        }

        return count($payload);
    }

    /** Position × count, or 0 when Bing has no position (-1 or missing). */
    private function weighted(mixed $position, int $count): float
    {
        $position = is_numeric($position) ? (float) $position : -1.0;

        return $position > 0 ? $position * $count : 0.0;
    }
}
