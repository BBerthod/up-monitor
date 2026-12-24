<?php

namespace App\Services\Keywords;

use App\Models\DataForSeoSpend;
use App\Models\KeywordResearch;
use App\Models\KeywordResearchRow;
use App\Models\TrackedKeyword;
use App\Services\DataForSeo\DataForSeoBudgetExceeded;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\DataForSeo\DataForSeoSpendLedger;
use App\Services\Serp\SerpRequestRefused;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * On-demand keyword research through DataForSEO Labs: from seed keywords, keyword_ideas
 * (match "broad" or "phrase") or keyword_suggestions (match "contains", one call per seed);
 * from a domain, keywords_for_site. Each returns volume, difficulty, CPC, competition, intent
 * and the 12-month trend, logged in the research ledger under its budget. An identical
 * research inside the cache window is served from the database for free.
 */
class KeywordResearchService
{
    public const ENDPOINT_IDEAS = 'labs/keyword_ideas';

    public const ENDPOINT_SITE = 'labs/keywords_for_site';

    public const ENDPOINT_SUGGESTIONS = 'labs/keyword_suggestions';

    private const PATHS = [
        self::ENDPOINT_IDEAS => '/dataforseo_labs/google/keyword_ideas/live',
        self::ENDPOINT_SUGGESTIONS => '/dataforseo_labs/google/keyword_suggestions/live',
        self::ENDPOINT_SITE => '/dataforseo_labs/google/keywords_for_site/live',
    ];

    public function __construct(private DataForSeoSpendLedger $ledger, private DataForSeoClient $client) {}

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    /** Highest cost of a research: every task billed, every requested keyword returned. */
    public function estimateUsd(ResearchQuery $query): float
    {
        $tasks = $query->taskCount();

        return $tasks * ((float) config('monitoring.dataforseo.labs.cost_per_task_usd', 0.012)
            + $query->limitPerTask() * (float) config('monitoring.dataforseo.labs.cost_per_row_usd', 0.00012));
    }

    public static function endpoint(ResearchQuery $query): string
    {
        return match (true) {
            $query->mode === KeywordResearch::MODE_DOMAIN => self::ENDPOINT_SITE,
            $query->match === ResearchQuery::MATCH_CONTAINS => self::ENDPOINT_SUGGESTIONS,
            default => self::ENDPOINT_IDEAS,
        };
    }

    /** @return array{budget_usd: string, spent_usd: string, remaining_usd: string} */
    public function budget(int $teamId): array
    {
        $budget = $this->ledger->budgetUsd();
        $spent = DataForSeoSpend::spentThisMonth($teamId);

        return ['budget_usd' => self::money($budget), 'spent_usd' => self::money($spent),
            'remaining_usd' => self::money(max(0.0, $budget - $spent))];
    }

    /**
     * Identity of a research: normalized seeds (deduplicated, sorted) or domain, market, limit,
     * match and the filters sent to DataForSEO, since they change which keywords come back.
     */
    public static function cacheKey(ResearchQuery $query): string
    {
        return hash('sha256', json_encode([$query->mode, $query->seeds, $query->domain, $query->market, $query->limit, $query->filters, $query->match]));
    }

    public function cached(int $teamId, ResearchQuery $query): ?KeywordResearch
    {
        $since = CarbonImmutable::now()->subDays(max(1, (int) config('monitoring.dataforseo.keyword_research.cache_days', 30)));

        return KeywordResearch::query()->where('team_id', $teamId)->where('cache_key', self::cacheKey($query))
            ->where('checked_at', '>=', $since)->orderByDesc('checked_at')->orderByDesc('id')->first();
    }

    /**
     * @return array{research: KeywordResearch, source: string}
     *
     * @throws DataForSeoBudgetExceeded Before any call when the estimate does not fit the budget.
     * @throws LockTimeoutException When the same research is still running elsewhere.
     * @throws SerpRequestRefused|RuntimeException When the provider refused or failed the call.
     */
    public function research(int $teamId, ?int $siteId, ResearchQuery $query): array
    {
        $cached = $this->cached($teamId, $query);
        if ($cached !== null) {
            return ['research' => $cached, 'source' => 'cache'];
        }

        // One payer per research: a concurrent identical call waits, then reads the stored one.
        $wait = max(0, (int) config('monitoring.dataforseo.keyword_research.lock_wait_seconds', 30));

        return Cache::lock('keyword-research:'.$teamId.':'.self::cacheKey($query), 60 + 120 * $query->taskCount())->block($wait, function () use ($teamId, $siteId, $query): array {
            $cached = $this->cached($teamId, $query);
            if ($cached !== null) {
                return ['research' => $cached, 'source' => 'cache'];
            }

            return ['research' => $this->call($teamId, $siteId, $query), 'source' => 'live'];
        });
    }

    private function call(int $teamId, ?int $siteId, ResearchQuery $query): KeywordResearch
    {
        $endpoint = self::endpoint($query);
        $market = (array) config("monitoring.keyword_serp.markets.{$query->market}");
        $payload = [
            'location_code' => (int) $market['location_code'],
            'language_code' => (string) $market['language_code'],
            'limit' => $query->limitPerTask(),
        ];
        $filters = $this->providerFilters($query->filters);
        if ($filters !== null) {
            $payload['filters'] = $filters;
        }

        if ($endpoint === self::ENDPOINT_SUGGESTIONS) {
            // A live call takes one task: one keyword_suggestions call per seed, in seed order.
            $tasks = array_map(fn (string $seed): array => ['keyword' => $seed] + $payload, $query->seeds);
            $call = $this->ledger->postEach($teamId, $siteId, $endpoint, self::PATHS[$endpoint], $tasks, $this->estimateUsd($query));
        } else {
            $payload += $query->mode === KeywordResearch::MODE_SEEDS
                ? ['keywords' => $query->seeds] + ($query->match === ResearchQuery::MATCH_PHRASE ? ['closely_variants' => true] : [])
                : ['target' => $query->domain];
            $call = $this->ledger->post($teamId, $siteId, $endpoint, self::PATHS[$endpoint], [$payload], $this->estimateUsd($query));
        }

        $items = [];
        $totalCount = null;
        $failed = [];
        foreach (array_values($call->response['tasks']) as $i => $task) {
            if (($task['status_code'] ?? null) !== 20000) {
                // With "contains", the other seeds' calls are paid and kept: the research is
                // stored as partial and names the seeds that failed, so only those are run again.
                $failed[] = [
                    'seed' => $endpoint === self::ENDPOINT_SUGGESTIONS ? ($query->seeds[$i] ?? null) : null,
                    'status_code' => is_int($task['status_code'] ?? null) ? $task['status_code'] : null,
                    'status_message' => mb_substr((string) ($task['status_message'] ?? 'unknown'), 0, 200),
                ];

                continue;
            }
            $result = is_array($task['result'][0] ?? null) ? $task['result'][0] : [];
            if (isset($result['total_count']) && is_numeric($result['total_count'])) {
                $totalCount = ($totalCount ?? 0) + (int) $result['total_count'];
            }
            // With "contains", every keyword of a task belongs to that task's seed.
            $seed = $endpoint === self::ENDPOINT_SUGGESTIONS ? ($query->seeds[$i] ?? null) : null;
            foreach (array_filter($result['items'] ?? [], 'is_array') as $item) {
                $items[] = ['item' => $item, 'seed' => $seed];
            }
        }
        if (count($failed) === count($call->response['tasks'])) {
            throw new RuntimeException('DataForSEO Labs task failed: '.($failed[0]['status_message'] ?? 'no task returned'));
        }
        $rows = $this->rows($items, $query);

        return DB::transaction(function () use ($teamId, $siteId, $query, $payload, $totalCount, $rows, $call, $failed): KeywordResearch {
            $research = KeywordResearch::create([
                'team_id' => $teamId,
                'site_id' => $siteId,
                'mode' => $query->mode,
                'seed_keywords' => $query->mode === KeywordResearch::MODE_SEEDS ? $query->seeds : null,
                'target_domain' => $query->domain,
                'market' => $query->market,
                'location_code' => $payload['location_code'],
                'language_code' => $payload['language_code'],
                'limit' => $query->limit,
                'filters' => self::storedFilters($query, $failed),
                'cache_key' => self::cacheKey($query),
                'total_count' => $totalCount,
                'items_count' => count($rows),
                'dataforseo_spend_id' => $call->spend->id,
                'checked_at' => now(),
            ]);
            foreach (array_chunk($rows, 200) as $chunk) {
                $research->rows()->createMany($chunk);
            }

            return $research->setRelation('spend', $call->spend);
        });
    }

    /**
     * Filters column: the filters sent, plus the match of a seed research and the seeds whose
     * call failed in a partial research.
     *
     * @param  list<array{seed: ?string, status_code: ?int, status_message: string}>  $failed
     * @return array<string, mixed>|null
     */
    private static function storedFilters(ResearchQuery $query, array $failed): ?array
    {
        $stored = $query->filters + ($query->match === null ? [] : ['match' => $query->match])
            + ($failed === [] ? [] : ['failed_seeds' => $failed]);

        return $stored === [] ? null : $stored;
    }

    /**
     * DataForSEO filter array: one condition alone, several joined by "and". The include words
     * form one group of "keyword like %word%" conditions joined by "or", so DataForSEO applies
     * them before the limit.
     *
     * @param  array{min_volume?: int, max_difficulty?: int, intent?: string, include?: list<string>}  $filters
     * @return array<int, mixed>|null
     */
    private function providerFilters(array $filters): ?array
    {
        $conditions = [];
        if (isset($filters['min_volume'])) {
            $conditions[] = ['keyword_info.search_volume', '>=', $filters['min_volume']];
        }
        if (isset($filters['max_difficulty'])) {
            $conditions[] = ['keyword_properties.keyword_difficulty', '<=', $filters['max_difficulty']];
        }
        if (isset($filters['intent'])) {
            $conditions[] = ['search_intent_info.main_intent', '=', $filters['intent']];
        }
        if (! empty($filters['include'])) {
            $words = [];
            foreach ($filters['include'] as $i => $word) {
                if ($i > 0) {
                    $words[] = 'or';
                }
                $words[] = ['keyword', 'like', '%'.$word.'%'];
            }
            $conditions[] = count($words) === 1 ? $words[0] : $words;
        }
        if ($conditions === []) {
            return null;
        }
        if (count($conditions) === 1) {
            return $conditions[0];
        }
        $joined = [];
        foreach ($conditions as $i => $condition) {
            if ($i > 0) {
                $joined[] = 'and';
            }
            $joined[] = $condition;
        }

        return $joined;
    }

    /**
     * Rows in DataForSEO order. With "contains", the tasks' keywords are merged by search volume
     * (highest first, a keyword found by two seeds kept for the first) and cut at the limit.
     *
     * @param  list<array{item: array<string, mixed>, seed: ?string}>  $items
     * @return list<array<string, mixed>>
     */
    private function rows(array $items, ResearchQuery $query): array
    {
        if ($query->taskCount() > 1) {
            usort($items, fn (array $a, array $b): int => ($b['item']['keyword_info']['search_volume'] ?? -1) <=> ($a['item']['keyword_info']['search_volume'] ?? -1));
        }
        $rows = [];
        $seen = [];
        foreach ($items as ['item' => $item, 'seed' => $taskSeed]) {
            if (count($rows) >= $query->limit) {
                break;
            }
            // keyword_ideas and keywords_for_site return the keyword data at the item's top level.
            $keyword = mb_substr(TrackedKeyword::normalize((string) ($item['keyword'] ?? '')), 0, 255);
            if ($keyword === '' || isset($seen[$keyword])) {
                continue;
            }
            $seen[$keyword] = true;
            $info = is_array($item['keyword_info'] ?? null) ? $item['keyword_info'] : [];
            $intent = $item['search_intent_info']['main_intent'] ?? null;
            $rows[] = [
                'keyword' => $keyword,
                'seed' => match (true) {
                    $query->mode === KeywordResearch::MODE_DOMAIN => $query->domain,
                    $taskSeed !== null => $taskSeed,
                    default => self::seedFor($keyword, $query->seeds),
                },
                'search_volume' => self::int($info['search_volume'] ?? null),
                'keyword_difficulty' => self::int($item['keyword_properties']['keyword_difficulty'] ?? null),
                'cpc' => is_numeric($info['cpc'] ?? null) ? round((float) $info['cpc'], 4) : null,
                'competition' => is_numeric($info['competition'] ?? null) ? round((float) $info['competition'], 4) : null,
                'intent' => is_string($intent) && $intent !== '' ? mb_substr($intent, 0, 16) : null,
                'monthly_searches' => self::monthly($info['monthly_searches'] ?? null),
                'position' => count($rows) + 1,
            ];
        }

        return $rows;
    }

    /**
     * keyword_ideas does not say which seed an idea comes from: the seed contained in the
     * keyword, else the seed sharing the most significant words with it, else null. A word
     * shorter than three letters or a common function word ("des", "pour", "the") does not
     * count, so "lundi de pâques 2026" is not attributed to "volume de terreau".
     *
     * @param  list<string>  $seeds
     */
    public static function seedFor(string $keyword, array $seeds): ?string
    {
        foreach ($seeds as $seed) {
            if (str_contains($keyword, $seed)) {
                return $seed;
            }
        }
        $words = array_flip(self::significantWords($keyword));
        $best = null;
        $bestShared = 0;
        foreach ($seeds as $seed) {
            $shared = count(array_intersect_key(array_flip(self::significantWords($seed)), $words));
            if ($shared > $bestShared) {
                [$best, $bestShared] = [$seed, $shared];
            }
        }

        return $best;
    }

    /** Function words of the research markets' languages, ignored when attributing a seed. */
    private const STOPWORDS = [
        'and', 'for', 'the', 'with', 'from', 'your', 'how', 'what',
        'des', 'les', 'une', 'aux', 'pour', 'par', 'sur', 'avec', 'dans', 'sans', 'est', 'qui', 'que', 'quoi', 'comment', 'son', 'ses', 'mon', 'mes', 'ton', 'tes',
        'der', 'die', 'das', 'und', 'für', 'mit', 'von', 'den', 'dem', 'ein', 'eine', 'wie', 'was',
        'los', 'las', 'del', 'con', 'por', 'para', 'una', 'qué', 'cómo',
        'gli', 'per', 'che', 'della', 'delle', 'degli', 'dei', 'come',
    ];

    /** @return list<string> */
    private static function significantWords(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($words, fn (string $word): bool => mb_strlen($word) >= 3 && ! in_array($word, self::STOPWORDS, true)));
    }

    /** @return list<array{year: int, month: int, search_volume: ?int}>|null */
    private static function monthly(mixed $months): ?array
    {
        if (! is_array($months) || $months === []) {
            return null;
        }
        $out = [];
        foreach (array_slice(array_values(array_filter($months, 'is_array')), 0, 12) as $month) {
            if (is_numeric($month['year'] ?? null) && is_numeric($month['month'] ?? null)) {
                $out[] = ['year' => (int) $month['year'], 'month' => (int) $month['month'], 'search_volume' => self::int($month['search_volume'] ?? null)];
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * Rows of a research with the tracked keyword of the team (or of the given site) on the
     * same market and keyword, read at answer time.
     *
     * @return list<array<string, mixed>>
     */
    public function keywords(KeywordResearch $research): array
    {
        $rows = KeywordResearchRow::query()->where('keyword_research_id', $research->id)->orderBy('position')->get();
        $tracked = TrackedKeyword::query()
            ->join('sites', 'sites.id', '=', 'tracked_keywords.site_id')
            ->where('sites.team_id', $research->team_id)
            ->when($research->site_id !== null, fn ($q) => $q->where('tracked_keywords.site_id', $research->site_id))
            ->where('tracked_keywords.market', $research->market)
            ->whereIn('tracked_keywords.keyword', $rows->pluck('keyword')->all())
            ->orderBy('tracked_keywords.id')
            ->pluck('tracked_keywords.id', 'tracked_keywords.keyword');

        return $rows->map(fn (KeywordResearchRow $row): array => [
            'keyword' => $row->keyword,
            'seed' => $row->seed,
            'search_volume' => $row->search_volume,
            'keyword_difficulty' => $row->keyword_difficulty,
            'cpc' => $row->cpc,
            'competition' => $row->competition,
            'intent' => $row->intent,
            'monthly_searches' => $row->monthly_searches,
            'tracked_keyword_id' => isset($tracked[$row->keyword]) ? (int) $tracked[$row->keyword] : null,
        ])->all();
    }

    /** @return array<string, mixed> */
    public function describe(KeywordResearch $research): array
    {
        return [
            'research_id' => $research->id,
            'site_id' => $research->site_id,
            'mode' => $research->mode,
            'seed_keywords' => $research->seed_keywords,
            'target_domain' => $research->target_domain,
            'market' => $research->market,
            'location_code' => $research->location_code,
            'language_code' => $research->language_code,
            'limit' => $research->limit,
            // Researches run before the match parameter existed used keyword_ideas in broad match.
            'match' => $research->mode === KeywordResearch::MODE_SEEDS ? ($research->filters['match'] ?? ResearchQuery::MATCH_BROAD) : null,
            'filters' => array_diff_key($research->filters ?? [], ['match' => true, 'failed_seeds' => true]) ?: null,
            // Seeds whose call failed: the research holds the other seeds' keywords only.
            'partial' => ! empty($research->filters['failed_seeds']),
            'failed_seeds' => $research->filters['failed_seeds'] ?? [],
            'total_count' => $research->total_count,
            'items_count' => $research->items_count,
            'checked_at' => $research->checked_at->utc()->toIso8601String(),
        ];
    }

    public static function money(float $amount): string
    {
        return number_format($amount, 6, '.', '');
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
