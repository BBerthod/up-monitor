<?php

namespace App\Services\Keywords;

use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Models\TrackedKeywordDaily;
use App\Services\KpiCollector;
use App\Services\SeoDailyCollector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class TrackedKeywordDailyCollector
{
    private const PAGE_SIZE = 25000;

    public function __construct(
        private readonly KpiCollector $kpiCollector,
        private readonly SeoDailyCollector $seoDailyCollector,
    ) {}

    public function collect(Site $site): int
    {
        try {
            $keywords = $site->trackedKeywords()->where('active', true)->get();

            if ($keywords->isEmpty()) {
                return 0;
            }

            $property = $this->seoDailyCollector->gscProperty($site);

            if ($property === null) {
                Log::warning('TrackedKeywordDailyCollector: no Search Console property', ['site_id' => $site->id]);

                return 0;
            }

            $token = $this->kpiCollector->googleAccessTokenFor(['https://www.googleapis.com/auth/webmasters.readonly']);

            if ($token === null) {
                Log::warning('TrackedKeywordDailyCollector: no Google access token', ['site_id' => $site->id]);

                return 0;
            }

            $lookup = [];

            foreach ($keywords as $keyword) {
                if ($keyword->gsc_country !== null) {
                    $lookup[TrackedKeyword::matchKey($keyword->keyword)][$keyword->gsc_country][] = $keyword->id;
                }
            }

            $from = now()->subDays((int) config('monitoring.keyword_serp.gsc_daily_refresh_days', 10))->toDateString();
            $to = now()->subDays(2)->toDateString();
            $maxRows = (int) config('monitoring.keyword_serp.gsc_daily_max_rows', 100000);
            /** @var array<string, array{tracked_keyword_id: int, day: string, clicks: int, impressions: int, weighted_position: float}> $daily */
            $daily = [];

            for ($start = 0; $start < $maxRows; $start += $limit) {
                $limit = min(self::PAGE_SIZE, $maxRows - $start);
                $response = Http::timeout(30)->withToken($token)
                    ->post("https://www.googleapis.com/webmasters/v3/sites/{$property}/searchAnalytics/query", [
                        'startDate' => $from,
                        'endDate' => $to,
                        'dimensions' => ['date', 'query', 'country'],
                        'aggregationType' => 'byProperty',
                        'rowLimit' => $limit,
                        'startRow' => $start,
                    ]);

                if (! $response->successful()) {
                    Log::warning('TrackedKeywordDailyCollector Google API error', ['site_id' => $site->id, 'status' => $response->status()]);

                    return 0;
                }

                $rows = $response->json('rows') ?? [];

                foreach ($rows as $row) {
                    $day = (string) ($row['keys'][0] ?? '');
                    $query = TrackedKeyword::matchKey((string) ($row['keys'][1] ?? ''));
                    $country = (string) ($row['keys'][2] ?? '');

                    if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $day < $from || $day > $to) {
                        continue;
                    }

                    foreach ($lookup[$query][$country] ?? [] as $id) {
                        $key = $id.'|'.$day;
                        $daily[$key] ??= ['tracked_keyword_id' => $id, 'day' => $day, 'clicks' => 0, 'impressions' => 0, 'weighted_position' => 0.0];
                        $impressions = (int) round((float) ($row['impressions'] ?? 0));
                        $daily[$key]['clicks'] += (int) round((float) ($row['clicks'] ?? 0));
                        $daily[$key]['impressions'] += $impressions;
                        // GSC may return variants (case, accents) that collapse to the same tracked query.
                        $daily[$key]['weighted_position'] += (float) ($row['position'] ?? 0) * $impressions;
                    }
                }

                if (count($rows) < $limit) {
                    break;
                }
            }

            return DB::transaction(function () use ($daily, $keywords): int {
                $payload = [];

                foreach ($daily as $row) {
                    $impressions = $row['impressions'];
                    $payload[] = [
                        'tracked_keyword_id' => $row['tracked_keyword_id'],
                        'day' => $row['day'],
                        'clicks' => $row['clicks'],
                        'impressions' => $impressions,
                        'ctr' => $impressions > 0 ? round($row['clicks'] / $impressions, 4) : 0,
                        'position' => $impressions > 0 ? round($row['weighted_position'] / $impressions, 2) : 0,
                        // The query dimensions do not include a page; never infer one.
                        'page' => null,
                    ];
                }

                foreach (array_chunk($payload, 500) as $chunk) {
                    TrackedKeywordDaily::upsert($chunk, ['tracked_keyword_id', 'day'], ['clicks', 'impressions', 'ctr', 'position', 'page']);
                }

                $totals = TrackedKeywordDaily::query()->whereIn('tracked_keyword_id', $keywords->modelKeys())
                    ->whereBetween('day', [now()->subDays(27)->toDateString(), now()->toDateString()])
                    ->selectRaw('tracked_keyword_id, SUM(impressions) as total')
                    ->groupBy('tracked_keyword_id')->pluck('total', 'tracked_keyword_id');
                $topDays = TrackedKeywordDaily::query()->whereIn('tracked_keyword_id', $keywords->modelKeys())
                    ->where('position', '>', 0)->where('position', '<=', 20)->where('impressions', '>', 0)
                    ->selectRaw('tracked_keyword_id, MAX(day) as last_day')
                    ->groupBy('tracked_keyword_id')->pluck('last_day', 'tracked_keyword_id');

                foreach ($keywords as $keyword) {
                    $keyword->gsc_impressions_28d = (int) ($totals[$keyword->id] ?? 0);
                    $lastDay = $topDays[$keyword->id] ?? null;

                    if ($lastDay !== null && ($keyword->last_seen_top20_at === null || $lastDay > $keyword->last_seen_top20_at->toDateString())) {
                        $keyword->last_seen_top20_at = $lastDay;
                    }

                    $keyword->save();
                }

                return count($payload);
            });
        } catch (Throwable $e) {
            Log::warning('TrackedKeywordDailyCollector Google read failed', ['site_id' => $site->id, 'error' => $e->getMessage()]);

            return 0;
        }
    }
}
