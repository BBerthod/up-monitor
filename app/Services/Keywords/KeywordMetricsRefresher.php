<?php

namespace App\Services\Keywords;

use App\Models\TrackedKeyword;
use App\Services\DataForSeo\DataForSeoBudgetExceeded;
use App\Services\DataForSeo\DataForSeoSpendLedger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Monthly search volume (Google Ads) and difficulty (DataForSEO Labs) of tracked keywords. The
 * keywords of one team are grouped by market, up to 1,000 per task, so a market costs one task
 * per endpoint whatever the number of sites.
 */
class KeywordMetricsRefresher
{
    public const MAX_KEYWORDS_PER_TASK = 1000;

    public const SEARCH_VOLUME_ENDPOINT = 'keywords_data/google_ads_search_volume';

    public const DIFFICULTY_ENDPOINT = 'labs/bulk_keyword_difficulty';

    public function __construct(private DataForSeoSpendLedger $ledger) {}

    /**
     * Google Ads refuses a whole task for one keyword over 80 characters or 10 words, or with
     * symbols it does not accept: such keywords get a difficulty but no search volume.
     */
    public static function acceptedByGoogleAds(string $keyword): bool
    {
        return mb_strlen($keyword) <= 80
            && count(preg_split('/\s+/u', trim($keyword)) ?: []) <= 10
            && preg_match("/^[\\p{L}\\p{N}\\s'&.+-]+$/u", $keyword) === 1;
    }

    /** @return list<Collection<int, TrackedKeyword>> One batch per task: same market, at most 1,000 keywords. */
    public function batches(Collection $keywords): array
    {
        $batches = [];
        foreach ($keywords->groupBy(fn (TrackedKeyword $keyword): string => $keyword->location_code.'|'.$keyword->language_code) as $group) {
            foreach ($group->chunk(self::MAX_KEYWORDS_PER_TASK) as $chunk) {
                $batches[] = $chunk->values();
            }
        }

        return $batches;
    }

    /** Highest cost of the two calls of one batch. */
    public function estimateUsd(Collection $batch): float
    {
        return (float) config('monitoring.dataforseo.keyword_metrics.search_volume_cost_per_task_usd', 0.075)
            + (float) config('monitoring.dataforseo.keyword_metrics.difficulty_cost_per_task_usd', 0.01)
            + $batch->count() * (float) config('monitoring.dataforseo.keyword_metrics.difficulty_cost_per_keyword_usd', 0.0001);
    }

    /**
     * Refresh one batch of a team. A failed call leaves its metric unchanged; the keywords are
     * marked checked as soon as one of the two calls succeeded.
     *
     * @param  Collection<int, TrackedKeyword>  $batch
     * @return array{search_volume: bool, keyword_difficulty: bool}
     *
     * @throws DataForSeoBudgetExceeded
     */
    public function refresh(int $teamId, Collection $batch): array
    {
        $first = $batch->first();
        $siteIds = $batch->pluck('site_id')->unique();
        $siteId = $siteIds->count() === 1 ? (int) $siteIds->first() : null;
        $base = ['location_code' => $first->location_code, 'language_code' => $first->language_code];

        $volumes = null;
        $eligible = $batch->filter(fn (TrackedKeyword $keyword): bool => self::acceptedByGoogleAds($keyword->keyword));
        if ($eligible->isNotEmpty()) {
            $volumes = $this->call($teamId, $siteId, self::SEARCH_VOLUME_ENDPOINT, '/keywords_data/google_ads/search_volume/live',
                $base + ['keywords' => $eligible->pluck('keyword')->unique()->values()->all()],
                (float) config('monitoring.dataforseo.keyword_metrics.search_volume_cost_per_task_usd', 0.075),
                fn (array $task): array => $task['result'] ?? [], 'search_volume');
        }
        // Volumes already paid for are saved even when the budget stops the second call.
        $exceeded = null;
        try {
            $difficulties = $this->call($teamId, $siteId, self::DIFFICULTY_ENDPOINT, '/dataforseo_labs/google/bulk_keyword_difficulty/live',
                $base + ['keywords' => $batch->pluck('keyword')->unique()->values()->all()],
                (float) config('monitoring.dataforseo.keyword_metrics.difficulty_cost_per_task_usd', 0.01)
                    + $batch->count() * (float) config('monitoring.dataforseo.keyword_metrics.difficulty_cost_per_keyword_usd', 0.0001),
                fn (array $task): array => $task['result'][0]['items'] ?? [], 'keyword_difficulty');
        } catch (DataForSeoBudgetExceeded $e) {
            [$difficulties, $exceeded] = [null, $e];
        }

        $now = now();
        foreach ($batch as $keyword) {
            $key = TrackedKeyword::matchKey($keyword->keyword);
            $changes = ['metrics_checked_at' => $now];
            // A keyword the provider returned without data gets null: unknown, not zero.
            if ($volumes !== null && self::acceptedByGoogleAds($keyword->keyword)) {
                $changes['search_volume'] = $volumes[$key] ?? null;
            }
            if ($difficulties !== null) {
                $changes['keyword_difficulty'] = $difficulties[$key] ?? null;
            }
            if ($volumes !== null || $difficulties !== null) {
                $keyword->forceFill($changes)->save();
            }
        }
        if ($exceeded !== null) {
            throw $exceeded;
        }

        return ['search_volume' => $volumes !== null, 'keyword_difficulty' => $difficulties !== null];
    }

    /**
     * @param  callable(array<string, mixed>): array<int, mixed>  $rows
     * @return ?array<string, ?int> Values by keyword match key, or null when the call failed.
     *
     * @throws DataForSeoBudgetExceeded
     */
    private function call(int $teamId, ?int $siteId, string $endpoint, string $path, array $payload, float $estimate, callable $rows, string $field): ?array
    {
        try {
            $call = $this->ledger->post($teamId, $siteId, $endpoint, $path, [$payload], $estimate);
            $task = $call->response['tasks'][0] ?? [];
            if (($task['status_code'] ?? null) !== 20000) {
                throw new RuntimeException('Task failed: '.mb_substr((string) ($task['status_message'] ?? 'unknown'), 0, 200));
            }
        } catch (DataForSeoBudgetExceeded $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::channel('serp')->warning('Keyword metrics call failed', ['team_id' => $teamId, 'endpoint' => $endpoint, 'error' => $e->getMessage()]);

            return null;
        }

        $values = [];
        foreach ($rows($task) as $row) {
            if (is_array($row) && is_string($row['keyword'] ?? null)) {
                $values[TrackedKeyword::matchKey($row['keyword'])] = is_numeric($row[$field] ?? null) ? (int) $row[$field] : null;
            }
        }

        return $values;
    }
}
