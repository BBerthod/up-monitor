<?php

namespace App\Services\Serp;

use App\Models\SerpTask;
use App\Models\TrackedKeyword;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

class SerpBudgetGuard
{
    /**
     * Decide for one team's budget (the whole instance when no team is given). Only the
     * dispatch logs its decision: a page that displays the budget passes $log = false.
     */
    public function decide(?int $teamId = null, bool $log = true): BudgetDecision
    {
        $now = CarbonImmutable::now('UTC');
        $daysRemaining = $now->diffInSeconds($now->startOfMonth()->addMonth()) / 86400;
        $budget = (float) config('monitoring.keyword_serp.budget_monthly_usd', 7);
        $intervals = config('monitoring.keyword_serp.intervals_days');
        $spent = SerpTask::spentThisMonth($teamId);
        $blocked = $spent >= $budget * 110 / 100;
        $allowed = $blocked ? [] : ($spent >= $budget ? ['daily'] : ['daily', 'weekly', 'monthly']);

        $stats = TrackedKeyword::query()->onActiveSites($teamId)->where('active', true)->whereIn('tier', $allowed)
            ->select('tier')->selectRaw('COUNT(*) AS keyword_count')
            ->selectRaw('SUM(CASE WHEN last_position IS NOT NULL AND last_position <= ? THEN 1 ELSE 2 END) AS pages', [
                (int) config('monitoring.keyword_serp.depth_short_max_position', 7),
            ])->groupBy('tier')->toBase()->get();
        $averages = SerpTask::query()->join('tracked_keywords', 'tracked_keywords.id', '=', 'serp_tasks.tracked_keyword_id')
            ->when($teamId !== null, fn ($query) => $query->where('serp_tasks.team_id', $teamId))
            ->whereIn('tracked_keywords.tier', $allowed)
            ->where('serp_tasks.posted_at', '>=', $now->subDays(30))->where('serp_tasks.posted_at', '<=', $now)
            ->select('tracked_keywords.tier')->selectRaw('AVG(serp_tasks.cost_usd) AS average_cost')
            ->groupBy('tracked_keywords.tier')->toBase()->pluck('average_cost', 'tier');

        $unitCosts = [];
        foreach ($stats as $row) {
            // Verification adds one fixed page per task, regardless of requested depth.
            // Old, cheaper observations must not hide that fee during rollout.
            $minimum = (float) config('monitoring.keyword_serp.cost_per_serp_page_usd', 0.0006)
                * ((int) $row->pages / (int) $row->keyword_count + 1);
            $unitCosts[$row->tier] = max((float) ($averages[$row->tier] ?? 0), $minimum);
        }

        $project = function (array $effective) use ($spent, $stats, $unitCosts, $daysRemaining): float {
            $projection = $spent;
            foreach ($stats as $row) {
                // Amortize checks so a longer interval lowers the estimate for the month.
                $checks = $daysRemaining / $effective[$row->tier];
                $projection += (int) $row->keyword_count * $checks * $unitCosts[$row->tier];
            }

            return $projection;
        };
        $projected = $project($intervals);
        if ($spent < $budget && $projected > $budget) {
            foreach (['monthly', 'weekly'] as $tier) {
                foreach (config("monitoring.keyword_serp.stretch_steps.{$tier}") as $days) {
                    $intervals[$tier] = max($intervals[$tier], (int) $days);
                    $projected = $project($intervals);
                    if ($projected <= $budget) {
                        break 2;
                    }
                }
            }
        }

        if ($log) {
            Log::channel('serp')->info('SERP budget decision', ($teamId !== null ? ['team_id' => $teamId] : []) + [
                'intervals' => $intervals,
                'budget_usd' => $budget,
                'spent_usd' => $spent,
                'projected_usd' => $projected,
                'allowed_tiers' => $allowed,
                'blocked' => $blocked,
            ]);
        }

        return new BudgetDecision($intervals, $allowed, $spent, $projected, $blocked, $budget, $unitCosts);
    }
}
