<?php

namespace App\Services\Labs;

use App\Models\LabsSnapshot;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\DataForSeo\DataForSeoBudgetExceeded;
use App\Services\DataForSeo\DataForSeoSpendLedger;
use App\Services\Keywords\MarketResolver;
use App\Services\Serp\SerpRequestRefused;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Monthly DataForSEO Labs discovery of a site: the keywords it ranks for and the domains that
 * compete with it, on the site's market. Each call is paid and goes through the spend ledger.
 */
class LabsDiscovery
{
    private const ENDPOINTS = [
        LabsSnapshot::KIND_RANKED_KEYWORDS => ['labs/ranked_keywords', '/dataforseo_labs/google/ranked_keywords/live', 'ranked_keywords_limit'],
        LabsSnapshot::KIND_COMPETITORS => ['labs/competitors_domain', '/dataforseo_labs/google/competitors_domain/live', 'competitors_limit'],
    ];

    public function __construct(private DataForSeoSpendLedger $ledger, private MarketResolver $markets) {}

    /** Market of the site: its primary locale, otherwise the market most of its active keywords use. */
    public function marketFor(Site $site): ?string
    {
        $market = $this->markets->forPage($site, '/');
        if ($market !== null) {
            return $market;
        }
        $market = TrackedKeyword::query()->where('site_id', $site->id)->where('active', true)
            ->select('market')->selectRaw('COUNT(*) AS total')->groupBy('market')
            ->orderByDesc('total')->orderBy('market')->value('market');

        return is_string($market) && array_key_exists($market, config('monitoring.keyword_serp.markets', [])) ? $market : null;
    }

    public function targetFor(Site $site): string
    {
        $host = strtolower(trim($site->resolvedPrimaryDomain()));
        $host = (string) (parse_url(str_contains($host, '://') ? $host : 'https://'.$host, PHP_URL_HOST) ?: $host);

        return preg_replace('/^www\./', '', $host) ?? $host;
    }

    public function limit(string $kind): int
    {
        return max(1, (int) config('monitoring.dataforseo.labs.'.$this->endpoint($kind)[2]));
    }

    /** Highest cost of one call: every requested row returned. */
    public function estimateUsd(string $kind): float
    {
        return (float) config('monitoring.dataforseo.labs.cost_per_task_usd', 0.012)
            + $this->limit($kind) * (float) config('monitoring.dataforseo.labs.cost_per_row_usd', 0.00012);
    }

    /**
     * @throws DataForSeoBudgetExceeded
     * @throws SerpRequestRefused
     * @throws RuntimeException
     */
    public function discover(Site $site, string $kind, string $market): LabsSnapshot
    {
        [$endpoint, $path] = $this->endpoint($kind);
        $attributes = $this->markets->attributes($market);
        $target = $this->targetFor($site);
        $payload = [
            'target' => $target,
            'location_code' => $attributes['location_code'],
            'language_code' => config("monitoring.keyword_serp.markets.{$market}.language_code"),
            'limit' => $this->limit($kind),
        ];
        if ($kind === LabsSnapshot::KIND_RANKED_KEYWORDS) {
            // Organic positions only, most valuable first, so the row limit keeps what matters.
            $payload['item_types'] = ['organic'];
            $payload['order_by'] = ['ranked_serp_element.serp_item.etv,desc'];
        }

        $call = $this->ledger->post($site->team_id, $site->id, $endpoint, $path, [$payload], $this->estimateUsd($kind));
        $task = $call->response['tasks'][0] ?? [];
        if (($task['status_code'] ?? null) !== 20000) {
            throw new RuntimeException('DataForSEO Labs task failed: '.mb_substr((string) ($task['status_message'] ?? 'unknown'), 0, 200));
        }
        $result = is_array($task['result'][0] ?? null) ? $task['result'][0] : [];
        $items = array_values(array_filter($result['items'] ?? [], 'is_array'));
        $spendId = $call->spend->id;

        return DB::transaction(function () use ($site, $kind, $market, $attributes, $target, $result, $items, $spendId): LabsSnapshot {
            $snapshot = LabsSnapshot::create([
                'site_id' => $site->id,
                'kind' => $kind,
                'market' => $market,
                'location_code' => $attributes['location_code'],
                'language_code' => (string) config("monitoring.keyword_serp.markets.{$market}.language_code"),
                'target' => $target,
                'total_count' => isset($result['total_count']) ? (int) $result['total_count'] : null,
                'items_count' => 0,
                'dataforseo_spend_id' => $spendId,
                'fetched_at' => now(),
            ]);
            $rows = $kind === LabsSnapshot::KIND_RANKED_KEYWORDS
                ? $this->rankedKeywordRows($items) : $this->competitorRows($items, $target);
            foreach (array_chunk($rows, 200) as $chunk) {
                $kind === LabsSnapshot::KIND_RANKED_KEYWORDS
                    ? $snapshot->rankedKeywords()->createMany($chunk) : $snapshot->competitors()->createMany($chunk);
            }
            $snapshot->update(['items_count' => count($rows)]);

            return $snapshot;
        });
    }

    /** @return array{string, string, string} */
    private function endpoint(string $kind): array
    {
        return self::ENDPOINTS[$kind] ?? throw new InvalidArgumentException("Unknown Labs kind: {$kind}");
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function rankedKeywordRows(array $items): array
    {
        $rows = [];
        foreach ($items as $item) {
            $keyword = TrackedKeyword::normalize((string) ($item['keyword_data']['keyword'] ?? ''));
            if ($keyword === '') {
                continue;
            }
            $info = $item['keyword_data']['keyword_info'] ?? [];
            $serp = $item['ranked_serp_element']['serp_item'] ?? [];
            $url = $serp['url'] ?? null;
            $rows[] = [
                'keyword' => mb_substr($keyword, 0, 255),
                'search_volume' => $this->int($info['search_volume'] ?? null),
                'keyword_difficulty' => $this->int($item['keyword_data']['keyword_properties']['keyword_difficulty'] ?? null),
                'cpc' => is_numeric($info['cpc'] ?? null) ? round((float) $info['cpc'], 4) : null,
                'serp_type' => is_string($serp['type'] ?? null) ? mb_substr($serp['type'], 0, 32) : null,
                'position' => $this->int($serp['rank_group'] ?? null),
                'rank_absolute' => $this->int($serp['rank_absolute'] ?? null),
                'url' => is_string($url) ? mb_substr($url, 0, 2048) : null,
                'etv' => is_numeric($serp['etv'] ?? null) ? (float) $serp['etv'] : null,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function competitorRows(array $items, string $target): array
    {
        $rows = [];
        foreach ($items as $item) {
            $domain = strtolower(trim((string) ($item['domain'] ?? '')));
            // Labs lists the target itself among its competitors.
            if ($domain === '' || preg_replace('/^www\./', '', $domain) === $target) {
                continue;
            }
            $organic = $item['full_domain_metrics']['organic'] ?? [];
            $rows[] = [
                'domain' => mb_substr($domain, 0, 255),
                'avg_position' => is_numeric($item['avg_position'] ?? null) ? (float) $item['avg_position'] : null,
                'intersections' => $this->int($item['intersections'] ?? null),
                'organic_etv' => is_numeric($organic['etv'] ?? null) ? (float) $organic['etv'] : null,
                'organic_count' => $this->int($organic['count'] ?? null),
            ];
        }

        return $rows;
    }

    private function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
