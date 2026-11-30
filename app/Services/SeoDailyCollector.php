<?php

namespace App\Services;

use App\Enums\SearchEngine;
use App\Models\SeoDaily;
use App\Models\Site;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Collects the per-day Search Console and Bing series of a site into seo_daily.
 *
 * KpiCollector only keeps a rolling 28-day aggregate; a before/after comparison
 * around a milestone needs the daily figures. Every write is an upsert on
 * (site_id, engine, day): Search Console revises its most recent days, so
 * re-reading a window overwrites it instead of duplicating it. Nothing here
 * throws — a failing engine must never break the KPI collection around it.
 */
class SeoDailyCollector
{
    /** Window read the first time a site is collected (days back from today). */
    public const INITIAL_BACKFILL_DAYS = 480;

    /** Window re-read on every later run, since recent Search Console days get revised. */
    public const REFRESH_DAYS = 10;

    /** Search Console data is final-ish only after about two days. */
    private const GSC_LAG_DAYS = 2;

    private const GSC_ROW_LIMIT = 25000;

    private const UPSERT_CHUNK = 500;

    public function __construct(private readonly KpiCollector $kpiCollector) {}

    /**
     * @param  int|null  $googleDays  Force the Google window (days back from today) instead of the default.
     * @return array{google: int, bing: int}
     */
    public function collect(Site $site, ?int $googleDays = null): array
    {
        $days = $googleDays ?? ($site->seoDaily()->where('engine', SearchEngine::GOOGLE->value)->exists()
            ? self::REFRESH_DAYS
            : self::INITIAL_BACKFILL_DAYS);

        return [
            'google' => $this->collectGoogle($site, now()->subDays($days), now()->subDays(self::GSC_LAG_DAYS)),
            'bing' => $this->collectBing($site),
        ];
    }

    /** Number of days written; 0 when the site, the credentials or the API do not allow a read. */
    public function collectGoogle(Site $site, CarbonInterface $from, CarbonInterface $to): int
    {
        try {
            $property = $this->gscProperty($site);

            if ($property === null) {
                Log::warning('SeoDailyCollector: no Search Console property for the site', ['site_id' => $site->id]);

                return 0;
            }

            $token = $this->kpiCollector->googleAccessTokenFor(['https://www.googleapis.com/auth/webmasters.readonly']);

            if ($token === null) {
                Log::warning('SeoDailyCollector: no Google access token', ['site_id' => $site->id]);

                return 0;
            }

            $response = Http::timeout(30)
                ->withToken($token)
                ->post("https://www.googleapis.com/webmasters/v3/sites/{$property}/searchAnalytics/query", [
                    'startDate' => $from->format('Y-m-d'),
                    'endDate' => $to->format('Y-m-d'),
                    'dimensions' => ['date'],
                    'rowLimit' => self::GSC_ROW_LIMIT,
                    'aggregationType' => 'byProperty',
                ]);

            if (! $response->successful()) {
                Log::warning('SeoDailyCollector Google API error', [
                    'site_id' => $site->id,
                    'status' => $response->status(),
                ]);

                return 0;
            }

            $rows = [];

            foreach ($response->json('rows') ?? [] as $row) {
                $day = (string) ($row['keys'][0] ?? '');

                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                    continue;
                }

                $rows[$day] = [
                    'day' => $day,
                    'clicks' => (int) round((float) ($row['clicks'] ?? 0)),
                    'impressions' => (int) round((float) ($row['impressions'] ?? 0)),
                    'ctr' => isset($row['ctr']) ? round((float) $row['ctr'], 4) : null,
                    'position' => isset($row['position']) ? round((float) $row['position'], 2) : null,
                ];
            }

            return $this->store($site, SearchEngine::GOOGLE, $rows);
        } catch (Throwable $e) {
            Log::warning('SeoDailyCollector Google read failed', ['site_id' => $site->id, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    /** Every day Bing returns is written; 0 when Bing is not configured for the site or fails. */
    public function collectBing(Site $site): int
    {
        $apiKey = config('services.bing.api_key');

        if (empty($apiKey) || empty($site->bing_url)) {
            return 0;
        }

        $apiSiteUrl = $this->kpiCollector->bingApiSiteUrl($site->bing_url);

        if ($apiSiteUrl === null) {
            Log::warning('SeoDailyCollector Bing: could not normalise bing_url', ['site_id' => $site->id]);

            return 0;
        }

        try {
            $response = Http::timeout(30)
                ->get(KpiCollector::BING_API_BASE.'/GetRankAndTrafficStats', [
                    'apikey' => $apiKey,
                    'siteUrl' => $apiSiteUrl,
                ]);

            if (! $response->successful()) {
                Log::warning('SeoDailyCollector Bing API error', [
                    'site_id' => $site->id,
                    'status' => $response->status(),
                ]);

                return 0;
            }

            $rows = [];

            // OData rows: { "Clicks": N, "Impressions": N, "Date": "/Date(<ms>-<tz>)/" }
            foreach ($response->json('d') ?? [] as $row) {
                if (! preg_match('/\/Date\((\d+)/', (string) ($row['Date'] ?? ''), $m)) {
                    continue;
                }

                $day = Carbon::createFromTimestampMsUTC((int) $m[1])->toDateString();
                $clicks = (int) round((float) ($row['Clicks'] ?? 0));
                $impressions = (int) round((float) ($row['Impressions'] ?? 0));

                $rows[$day] = [
                    'day' => $day,
                    'clicks' => $clicks,
                    'impressions' => $impressions,
                    'ctr' => $impressions > 0 ? round($clicks / $impressions, 4) : null,
                    'position' => null,
                ];
            }

            return $this->store($site, SearchEngine::BING, $rows);
        } catch (Throwable $e) {
            Log::warning('SeoDailyCollector Bing read failed', ['site_id' => $site->id, 'error' => $e->getMessage()]);

            return 0;
        }
    }

    /** URL-encoded Search Console property: the explicit one, else the URL-prefix form of the primary domain. */
    public function gscProperty(Site $site): ?string
    {
        if (! empty($site->gsc_property)) {
            return urlencode($site->gsc_property);
        }

        $domain = $site->resolvedPrimaryDomain();

        return $domain !== '' ? $this->kpiCollector->gscSiteUrl('https://'.$domain) : null;
    }

    /**
     * @param  array<string, array{day: string, clicks: int, impressions: int, ctr: ?float, position: ?float}>  $rows  keyed by day
     */
    private function store(Site $site, SearchEngine $engine, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $now = now();
        $payload = array_map(fn (array $row): array => $row + [
            'site_id' => $site->id,
            'engine' => $engine->value,
            'created_at' => $now,
            'updated_at' => $now,
        ], array_values($rows));

        foreach (array_chunk($payload, self::UPSERT_CHUNK) as $chunk) {
            SeoDaily::upsert($chunk, ['site_id', 'engine', 'day'], ['clicks', 'impressions', 'ctr', 'position', 'updated_at']);
        }

        return count($payload);
    }
}
