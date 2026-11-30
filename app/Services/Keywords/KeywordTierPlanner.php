<?php

namespace App\Services\Keywords;

use App\Models\Site;
use App\Models\TrackedKeyword;
use Illuminate\Support\Facades\DB;

class KeywordTierPlanner
{
    /** @return array{daily: int, weekly: int, monthly: int, changes: int} */
    public function plan(Site $site): array
    {
        return DB::transaction(function () use ($site): array {
            $now = now();
            $cutoff = $now->copy()->subWeeks((int) config('monitoring.keyword_serp.eligibility_weeks', 8));
            $cap = (int) config('monitoring.keyword_serp.weekly_cap_per_site', 100);
            $slots = min($cap, (int) config('monitoring.keyword_serp.daily_slots_per_site', 10));
            $intervals = config('monitoring.keyword_serp.intervals_days');
            // Unlocked, non-target pauses are read too: a brand keyword the planner paused must be able to come back.
            $keywords = $site->trackedKeywords()->where('active', true)
                ->where(fn ($query) => $query->where('tier', '!=', 'paused')
                    ->orWhere(fn ($paused) => $paused->where('tier_locked', false)->where('is_target', false)))
                ->orderByRaw('COALESCE(monthly_revenue, 0) DESC')
                ->orderByDesc('is_target')->orderByDesc('gsc_impressions_28d')
                ->orderByRaw('CASE WHEN last_position BETWEEN 4 AND 15 THEN 1 ELSE 0 END DESC')
                ->orderBy('id')->lockForUpdate()->get();
            $eligible = fn (TrackedKeyword $keyword): bool => $keyword->gsc_impressions_28d > 0
                || ($keyword->last_seen_top20_at !== null && $keyword->last_seen_top20_at->gt($cutoff));
            [$locked, $keywords] = $keywords->partition(fn (TrackedKeyword $keyword): bool => $keyword->tier_locked);
            $brandTerms = $this->brandTerms($site);
            $isBrand = fn (TrackedKeyword $keyword): bool => ! $keyword->is_target
                && $brandTerms !== [] && TrackedKeyword::containsWholeKey(TrackedKeyword::matchKey($keyword->keyword), $brandTerms);
            // A pause that is not a brand pause (set by keywords:cluster) is left alone, as before.
            $keywords = $keywords->reject(fn (TrackedKeyword $keyword): bool => $keyword->tier === 'paused' && ! $isBrand($keyword));
            [$min, $max] = array_map('floatval', config('monitoring.keyword_serp.daily_position_window', [3, 30]));
            $gscPositions = $this->latestGscPositions($keywords->modelKeys());
            $inWindow = function (TrackedKeyword $keyword) use ($min, $max, $gscPositions): bool {
                // The Search Console average is steadier than a single provider reading, which is the fallback.
                $position = $gscPositions[$keyword->id] ?? $keyword->last_position;

                return $position === null || ((float) $position >= $min && (float) $position <= $max);
            };
            // A hand-set keyword is never rewritten, yet it still occupies its slot and counts in the caps.
            $lockedDaily = $locked->where('tier', 'daily')->count();
            // Brand keywords are cheap wins: two weekly checks per site keep watch, the others are paused.
            // Brand pauses are reranked with the rest, so a paused one that overtakes a weekly one takes its place.
            [$brand, $keywords] = $keywords->partition($isBrand);
            $brandWeeklyIds = $brand->sortBy([['gsc_impressions_28d', 'desc'], ['id', 'asc']])
                ->take(max(0, (int) config('monitoring.keyword_serp.brand_weekly_max', 2)))->modelKeys();
            $dailyIds = $keywords->filter(fn (TrackedKeyword $keyword): bool => $eligible($keyword) && $inWindow($keyword))
                ->take(max(0, $slots - $lockedDaily))->modelKeys();
            $counts = [
                'daily' => $lockedDaily + count($dailyIds),
                'weekly' => $locked->where('tier', 'weekly')->count() + count($brandWeeklyIds),
                'monthly' => $locked->where('tier', 'monthly')->count(),
                'changes' => 0,
            ];
            $updates = [];

            foreach ($keywords->concat($brand) as $keyword) {
                if ($brand->contains($keyword)) {
                    $tier = in_array($keyword->id, $brandWeeklyIds, true) ? 'weekly' : 'paused';
                } elseif (in_array($keyword->id, $dailyIds, true)) {
                    $tier = 'daily';
                } elseif (($eligible($keyword) || $keyword->is_target) && $cap > $counts['daily'] + $counts['weekly']) {
                    $tier = 'weekly';
                    $counts['weekly']++;
                } else {
                    $tier = 'monthly';
                    $counts['monthly']++;
                }

                if ($keyword->tier === $tier) {
                    continue;
                }

                $keyword->forceFill([
                    'tier' => $tier,
                    'tier_changed_at' => $now,
                    'next_check_at' => $tier === 'paused'
                        ? $keyword->next_check_at
                        : ($keyword->last_checked_at?->copy()->addDays((int) $intervals[$tier]) ?? $now),
                    'updated_at' => $now,
                ]);
                $updates[] = $keyword->getAttributes();
                $counts['changes']++;
            }

            if ($updates !== []) {
                DB::table('tracked_keywords')->upsert($updates, ['id'], ['tier', 'tier_changed_at', 'next_check_at', 'updated_at']);
            }

            return $counts;
        });
    }

    /** @return list<string> */
    private function brandTerms(Site $site): array
    {
        $terms = [];

        foreach ($site->seoBrief()->first()?->brand_terms ?? [] as $term) {
            if (is_string($term) && strlen($key = TrackedKeyword::matchKey($term)) >= 3) {
                $terms[] = $key;
            }
        }

        return array_values(array_unique($terms));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, float|string>
     */
    private function latestGscPositions(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('tracked_keyword_daily as d')->whereIn('d.tracked_keyword_id', $ids)
            ->whereRaw('d.day = (SELECT MAX(l.day) FROM tracked_keyword_daily l WHERE l.tracked_keyword_id = d.tracked_keyword_id)')
            ->pluck('d.position', 'd.tracked_keyword_id')->all();
    }
}
