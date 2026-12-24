<?php

namespace App\Services\Serp;

use App\Models\SerpQuery;
use App\Models\SerpResult;
use App\Models\SerpSnapshot;
use App\Models\TrackedKeyword;
use App\Services\DataForSeo\DataForSeoBudgetExceeded;
use App\Services\DataForSeo\DataForSeoSpendLedger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Compares the Google top 10 of two queries on one market. Each side comes from the latest
 * snapshot of a tracked keyword, else from an on-demand check stored in serp_queries, both
 * inside the freshness window; only a query found in neither is paid for, through the ledger.
 */
class SerpOverlap
{
    public const LIVE_ENDPOINT = 'serp/organic_live_advanced';

    private const TOP = 10;

    public function __construct(private DataForSeoSpendLedger $ledger, private DataForSeoProvider $provider) {}

    public function isConfigured(): bool
    {
        return $this->provider->isConfigured();
    }

    /**
     * @return array{market: string, a: array<string, mixed>, b: array<string, mixed>, common: list<array{url: string, rank_a: int, rank_b: int}>, common_count: int, cost_usd: string}
     *
     * @throws DataForSeoBudgetExceeded When a check is needed and the monthly cap does not allow it.
     * @throws SerpRequestRefused|RuntimeException When the provider refused or failed a check.
     */
    public function compare(int $teamId, string $queryA, string $queryB, string $market): array
    {
        $cost = 0.0;
        $sides = [];
        foreach (['a' => $queryA, 'b' => $queryB] as $side => $query) {
            $sides[$side] = $this->top10($teamId, TrackedKeyword::normalize($query), $market);
            $cost += $sides[$side]['cost_usd'];
            unset($sides[$side]['cost_usd']);
        }

        $ranksB = [];
        foreach ($sides['b']['results'] as $result) {
            $key = self::normalizeUrl($result['url']);
            if ($key !== null) {
                $ranksB[$key] ??= $result['rank'];
            }
        }
        $common = [];
        foreach ($sides['a']['results'] as $result) {
            $key = self::normalizeUrl($result['url']);
            if ($key !== null && isset($ranksB[$key]) && ! isset($common[$key])) {
                $common[$key] = ['url' => $key, 'rank_a' => $result['rank'], 'rank_b' => $ranksB[$key]];
            }
        }

        return ['market' => $market, 'a' => $sides['a'], 'b' => $sides['b'], 'common' => array_values($common),
            'common_count' => count($common), 'cost_usd' => number_format($cost, 6, '.', '')];
    }

    /** Host without "www.", path without trailing slash; scheme, query string and fragment dropped. */
    public static function normalizeUrl(?string $url): ?string
    {
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
        if (! is_string($host) || $host === '') {
            return null;
        }
        $host = preg_replace('/^www\./', '', strtolower($host));
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');

        return $host.$path;
    }

    public function maxAgeDays(): int
    {
        return max(1, (int) config('monitoring.dataforseo.serp_overlap.max_age_days', 30));
    }

    /** @return array{query: string, source: string, checked_at: string, tracked_keyword_id: ?int, results: list<array<string, mixed>>, cost_usd: float} */
    private function top10(int $teamId, string $keyword, string $market): array
    {
        $since = CarbonImmutable::now()->subDays($this->maxAgeDays());

        $snapshot = SerpSnapshot::query()
            ->select('serp_snapshots.*')
            ->join('tracked_keywords', 'tracked_keywords.id', '=', 'serp_snapshots.tracked_keyword_id')
            ->join('sites', 'sites.id', '=', 'tracked_keywords.site_id')
            ->where('sites.team_id', $teamId)
            ->where('tracked_keywords.market', $market)
            ->where('tracked_keywords.keyword', $keyword)
            ->where('serp_snapshots.checked_at', '>=', $since)
            ->orderByDesc('serp_snapshots.checked_at')->orderByDesc('serp_snapshots.id')
            ->first();
        if ($snapshot !== null) {
            $results = SerpResult::query()->where('serp_snapshot_id', $snapshot->id)
                ->where('type', 'organic')->where('rank_group', '<=', self::TOP)
                ->orderBy('rank_group')->orderBy('rank_absolute')
                ->get(['rank_group', 'domain', 'url', 'title'])
                ->map(fn (SerpResult $result): array => ['rank' => $result->rank_group, 'domain' => $result->domain, 'url' => $result->url, 'title' => $result->title])
                ->all();

            return $this->side($keyword, 'tracked', $snapshot->checked_at, $snapshot->tracked_keyword_id, $results, 0.0);
        }

        $cached = $this->cached($teamId, $keyword, $market, $since);
        if ($cached !== null) {
            return $this->side($keyword, 'cache', $cached->checked_at, null, $cached->results, 0.0);
        }

        // One payer per query: a concurrent identical call waits, then reads the stored check.
        return Cache::lock('serp-overlap:'.$teamId.':'.$market.':'.md5($keyword), 120)->block(90, function () use ($teamId, $keyword, $market, $since): array {
            $cached = $this->cached($teamId, $keyword, $market, $since);
            if ($cached !== null) {
                return $this->side($keyword, 'cache', $cached->checked_at, null, $cached->results, 0.0);
            }
            $query = $this->check($teamId, $keyword, $market);

            return $this->side($keyword, 'live', $query->checked_at, null, $query->results, (float) ($query->spend?->cost_usd ?? 0));
        });
    }

    private function cached(int $teamId, string $keyword, string $market, CarbonImmutable $since): ?SerpQuery
    {
        return SerpQuery::query()->where('team_id', $teamId)->where('market', $market)->where('keyword', $keyword)
            ->where('checked_at', '>=', $since)->orderByDesc('checked_at')->orderByDesc('id')->first();
    }

    private function check(int $teamId, string $keyword, string $market): SerpQuery
    {
        $config = config("monitoring.keyword_serp.markets.{$market}");
        $payload = [
            'keyword' => $keyword,
            'location_code' => (int) $config['location_code'],
            'language_code' => (string) $config['language_code'],
            'device' => 'desktop',
            'depth' => self::TOP,
            'resolve_poisoned_results' => true,
        ];
        $call = $this->ledger->post($teamId, null, self::LIVE_ENDPOINT, '/serp/google/organic/live/advanced', [$payload],
            (float) config('monitoring.dataforseo.serp_overlap.estimate_usd', 0.005));

        $task = $call->response['tasks'][0] ?? [];
        if (($task['status_code'] ?? null) !== 20000) {
            throw new RuntimeException('DataForSEO SERP check failed.');
        }
        $serp = $this->provider->normalizeTask($task, (string) ($task['id'] ?? ''));
        $results = [];
        foreach ($serp->items as $item) {
            if ($item['type'] === 'organic' && $item['rank_group'] <= self::TOP) {
                $results[] = ['rank' => $item['rank_group'], 'domain' => $item['domain'], 'url' => $item['url'], 'title' => $item['title']];
            }
        }
        usort($results, fn (array $x, array $y): int => $x['rank'] <=> $y['rank']);

        return SerpQuery::create([
            'team_id' => $teamId,
            'market' => $market,
            'keyword' => $keyword,
            'location_code' => $payload['location_code'],
            'language_code' => $payload['language_code'],
            'results' => $results,
            'dataforseo_spend_id' => $call->spend->id,
            'checked_at' => $serp->checkedAt,
        ])->setRelation('spend', $call->spend);
    }

    /** @param  list<array<string, mixed>>  $results */
    private function side(string $keyword, string $source, \DateTimeInterface $checkedAt, ?int $trackedKeywordId, array $results, float $cost): array
    {
        return ['query' => $keyword, 'source' => $source, 'checked_at' => CarbonImmutable::instance($checkedAt)->utc()->toIso8601String(),
            'tracked_keyword_id' => $trackedKeywordId, 'results' => $results, 'cost_usd' => $cost];
    }
}
