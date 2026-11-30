<?php

namespace App\Services\Seo;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Site;
use App\Models\UrlIndexState;
use App\Services\KpiCollector;
use App\Services\SeoDailyCollector;
use App\Support\CircuitBreaker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

class UrlInspectionCollector
{
    public function __construct(
        private readonly TrackedPages $pages,
        private readonly KpiCollector $kpiCollector,
        private readonly SeoDailyCollector $seoDailyCollector,
    ) {}

    public function collect(Site $site, int $budget): int
    {
        try {
            return $this->inspect($site, $budget);
        } finally {
            $this->refreshInsight($site);
        }
    }

    private function inspect(Site $site, int $budget): int
    {
        if (empty($site->gsc_property)) {
            return 0;
        }

        $property = $this->seoDailyCollector->gscProperty($site);
        $key = 'url-inspection:'.$site->id;
        $urls = $this->pages->forSite($site);
        if ($budget <= 0 || $property === null || $urls->isEmpty() || CircuitBreaker::isOpen($key)) {
            return 0;
        }

        $latest = UrlIndexState::query()->where('site_id', $site->id)->latestPerUrl('inspected_at')->get()->keyBy('url_hash');
        $cutoff = now()->subDays(max(0, (int) config('monitoring.url_inspection.min_interval_days', 7)));
        $urls = $urls->filter(function (string $url) use ($latest, $cutoff): bool {
            $state = $latest->get(hash('sha256', $url));

            return $state === null || $state->inspected_at->lte($cutoff);
        })->sortBy(fn (string $url): int => $latest->get(hash('sha256', $url))?->inspected_at->getTimestamp() ?? PHP_INT_MIN);
        if ($urls->isEmpty()) {
            return 0;
        }

        $token = $this->kpiCollector->googleAccessTokenFor(['https://www.googleapis.com/auth/webmasters.readonly']);
        if ($token === null) {
            return 0;
        }

        $written = 0;
        // gscProperty is URL-encoded for the existing Search Analytics client.
        $property = urldecode($property);
        $propertyKey = 'url-inspection:property:'.hash('sha256', $property);
        foreach ($urls as $url) {
            if ($written >= $budget || ! $this->reserveQuota($site, $propertyKey)) {
                break;
            }

            try {
                $response = Http::timeout(30)->withToken($token)
                    ->post('https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', [
                        'inspectionUrl' => $url, 'siteUrl' => $property,
                    ]);
                if ($response->status() === 429) {
                    CircuitBreaker::recordFailure($key);
                    break;
                }
                $response->throw();
                $result = $response->json('inspectionResult.indexStatusResult');
                if (! is_array($result) || ! isset($result['verdict'])) {
                    throw new RuntimeException('Missing URL inspection result.');
                }
                CircuitBreaker::recordSuccess($key);
            } catch (Throwable $e) {
                CircuitBreaker::recordFailure($key);
                throw $e;
            }

            UrlIndexState::create([
                'site_id' => $site->id, 'url' => $url, 'url_hash' => hash('sha256', $url),
                'verdict' => $result['verdict'], 'coverage_state' => $result['coverageState'] ?? null,
                'indexing_state' => $result['indexingState'] ?? null, 'robots_txt_state' => $result['robotsTxtState'] ?? null,
                'page_fetch_state' => $result['pageFetchState'] ?? null, 'last_crawl_at' => $result['lastCrawlTime'] ?? null,
                'google_canonical' => $result['googleCanonical'] ?? null, 'user_canonical' => $result['userCanonical'] ?? null,
                'inspected_at' => now(),
            ]);
            $written++;
        }

        return $written;
    }

    private function reserveQuota(Site $site, string $propertyKey): bool
    {
        $day = now()->toDateString();
        $limits = [
            [$propertyKey.':minute', 600, 60],
            [$propertyKey.':'.$day, 2000, 86400],
            ['url-inspection:site:'.$site->id.':'.$day, max(0, (int) config('monitoring.url_inspection.daily_budget_per_site', 200)), 86400],
        ];
        foreach ($limits as [$key, $limit, $seconds]) {
            if ($limit <= 0 || RateLimiter::tooManyAttempts($key, $limit)) {
                return false;
            }
        }
        foreach ($limits as [$key, $limit, $seconds]) {
            RateLimiter::hit($key, $seconds);
        }

        return true;
    }

    private function refreshInsight(Site $site): void
    {
        $targets = $site->trackedKeywords()->where('active', true)->where('tier', '!=', 'paused')
            ->whereNotNull('target_url')->pluck('target_url')
            ->map(fn (string $url): ?string => TrackedPages::normalize($url))->filter()->unique();
        $hashes = $targets->map(fn (string $url): string => hash('sha256', $url))->all();
        // Rank in SQL to read only two inspections per target, regardless of history size.
        $ranked = DB::table('url_index_states')->where('site_id', $site->id)->whereIn('url_hash', $hashes)
            ->select('id')->selectRaw('ROW_NUMBER() OVER (PARTITION BY url_hash ORDER BY inspected_at DESC, id DESC) AS inspection_rank');
        $states = UrlIndexState::query()->whereIn('id', DB::query()->fromSub($ranked, 'ranked')->select('id')->where('inspection_rank', '<=', 2))
            ->orderByDesc('inspected_at')->orderByDesc('id')->get()->groupBy('url_hash');
        $findings = [];
        foreach ($states as $history) {
            if ($history->count() === 2 && $history[1]->verdict === 'PASS' && $history[0]->verdict !== 'PASS') {
                $findings[] = ['url' => $history[0]->url, 'previous_verdict' => 'PASS', 'verdict' => $history[0]->verdict];
            }
        }

        DB::transaction(function () use ($site, $findings): void {
            Insight::withoutGlobalScopes()->where('team_id', $site->team_id)->where('site_id', $site->id)
                ->where('type', InsightType::TARGET_PAGE_DEINDEXED->value)->whereNull('acknowledged_at')->delete();
            if ($findings !== []) {
                Insight::create([
                    'team_id' => $site->team_id, 'site_id' => $site->id, 'site' => $site->primary_domain,
                    'type' => InsightType::TARGET_PAGE_DEINDEXED, 'severity' => InsightSeverity::WARNING,
                    'title' => count($findings).' target page(s) no longer pass URL inspection',
                    'payload' => ['findings' => $findings], 'detected_at' => now(),
                ]);
            }
        });
    }
}
