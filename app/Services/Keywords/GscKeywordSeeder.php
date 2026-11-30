<?php

namespace App\Services\Keywords;

use App\Models\KeywordMetric;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\KpiCollector;
use Illuminate\Support\Facades\DB;

class GscKeywordSeeder
{
    public function __construct(
        private readonly KpiCollector $kpiCollector,
        private readonly MarketResolver $markets,
        private readonly SeedQueryFilter $filter,
    ) {}

    /** @return list<array{keyword: string, market: string}> */
    public function seed(Site $site, bool $dryRun = false): array
    {
        return $this->run($site, $dryRun)['created'];
    }

    /** @return array{created: list<array{keyword: string, market: string}>, skipped: list<array{query: string, reason: string}>} */
    public function run(Site $site, bool $dryRun = false): array
    {
        // Serialize seed/import on the site so concurrent runs cannot exceed the cap.
        return DB::transaction(function () use ($site, $dryRun): array {
            $created = [];
            $skipped = [];
            Site::query()->whereKey($site->id)->lockForUpdate()->firstOrFail();

            if ($site->seoBrief()->first()?->keyword_seeding === false) {
                return ['created' => [], 'skipped' => [['query' => '-', 'reason' => 'seeding_disabled']]];
            }

            $remaining = max(0, (int) config('monitoring.keyword_serp.weekly_cap_per_site', 100)
                - $site->trackedKeywords()->where('active', true)->count());
            $hostname = $this->kpiCollector->siteNameFromUrl('https://'.$site->resolvedPrimaryDomain());
            $latest = KeywordMetric::where('site', $hostname)->max('captured_at');

            if ($remaining === 0 || $latest === null) {
                return compact('created', 'skipped');
            }

            if ((float) KeywordMetric::where('site', $hostname)->where('captured_at', $latest)->sum('clicks') <= 0) {
                return ['created' => [], 'skipped' => [['query' => '-', 'reason' => 'E9']]];
            }

            $candidates = KeywordMetric::where('site', $hostname)
                ->where('captured_at', $latest)
                ->where('position', '<=', (float) config('monitoring.keyword_serp.seed_max_position', 50))
                ->where('impressions', '>=', (int) config('monitoring.keyword_serp.seed_min_impressions', 10))
                ->orderByDesc('impressions')->orderBy('id')->get();
            $seen = [];

            // Active and inactive alike: an inactive keyword must never come back under another spelling.
            foreach ($site->trackedKeywords()->get(['market', 'keyword']) as $existing) {
                $seen[$existing->market.'|'.TrackedKeyword::matchKey($existing->keyword)] = true;
            }

            foreach ($candidates as $candidate) {
                $market = $this->markets->forPage($site, $candidate->page);
                $keyword = TrackedKeyword::normalize($candidate->query);

                if ($market === null || $keyword === '') {
                    continue;
                }

                $key = $market.'|'.TrackedKeyword::matchKey($keyword);

                if (isset($seen[$key])) {
                    continue;
                }

                $reason = $this->filter->reason($candidate->query);

                if ($reason !== null) {
                    $skipped[] = ['query' => $candidate->query, 'reason' => $reason];

                    continue;
                }

                $seen[$key] = true;

                if (! $dryRun) {
                    $site->trackedKeywords()->create($this->markets->attributes($market) + [
                        'keyword' => $keyword,
                        'market' => $market,
                        'source' => 'gsc',
                        'tier' => 'weekly',
                        'next_check_at' => null,
                    ]);
                }

                $created[] = ['keyword' => $keyword, 'market' => $market];

                if (count($created) >= $remaining) {
                    break;
                }
            }

            return compact('created', 'skipped');
        });
    }
}
