<?php

namespace App\Console\Commands;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\SerpTask;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\Serp\BudgetDecision;
use App\Services\Serp\SerpBudgetGuard;
use App\Services\Serp\SerpTaskDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DispatchSerpChecksCommand extends Command
{
    /** Held for the whole run: a manual run must not post the keywords a running one is posting. */
    public const LOCK = 'keywords:dispatch-serp';

    protected $signature = 'keywords:dispatch-serp {--dry-run : Count due checks without writing or posting}';

    protected $description = 'Dispatch due SERP checks within each team\'s monthly budget.';

    public function handle(SerpBudgetGuard $guard, SerpTaskDispatcher $dispatcher): int
    {
        if ($this->option('dry-run')) {
            foreach ($this->dueTeamIds() as $teamId) {
                $decision = $guard->decide($teamId);
                $counts = $this->dueKeywords($teamId)->whereIn('tier', $decision->allowedTiers)
                    ->select('tier')->selectRaw('COUNT(*) AS total')->groupBy('tier')->pluck('total', 'tier');
                $this->line("team {$teamId}");
                foreach ($decision->intervals as $tier => $interval) {
                    $this->line("{$tier}: ".($counts[$tier] ?? 0));
                }
            }

            return self::SUCCESS;
        }

        // The scheduler's withoutOverlapping does not cover a manual run.
        $lock = Cache::lock(self::LOCK, 3600);
        if (! $lock->get()) {
            Log::channel('serp')->info('SERP dispatch deferred', ['reason' => 'dispatch_lock']);
            $this->warn('Another SERP dispatch is running; nothing sent.');

            return self::SUCCESS;
        }

        try {
            foreach ($this->dueTeamIds() as $teamId) {
                $this->dispatchTeam($teamId, $guard->decide($teamId), $dispatcher);
            }
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    private function dispatchTeam(int $teamId, BudgetDecision $decision, SerpTaskDispatcher $dispatcher): void
    {
        $this->line("team {$teamId}");
        if ($decision->blocked) {
            $this->recordBudgetInsights($decision, $teamId);
            $this->info('Monthly SERP budget exceeded; checks suspended.');

            return;
        }

        $dueByTier = $this->dueKeywords($teamId)->select('tier')->selectRaw('COUNT(*) AS total')->groupBy('tier')->pluck('total', 'tier')->all();
        Log::channel('serp')->info('SERP dispatch due', ['team_id' => $teamId, 'due_by_tier' => $dueByTier, 'allowed_tiers' => $decision->allowedTiers]);

        $sentUsd = 0.0;
        $stopped = false;
        // Due from midnight: the duration of a run must not push the next check past the next run.
        $today = now()->startOfDay();
        foreach ($decision->allowedTiers as $tier) {
            // Same thresholds as the guard: daily checks run up to 110 % of the budget, other tiers up to 100 %.
            $limit = $tier === 'daily' ? $decision->budgetUsd * 110 / 100 : $decision->budgetUsd;
            $unit = $decision->unitCostsUsd[$tier] ?? (intdiv((int) config('monitoring.keyword_serp.depth_default', 20) + 9, 10) + 1) * (float) config('monitoring.keyword_serp.cost_per_serp_page_usd', 0.0006);
            $nextCheckAt = $today->copy()->addDays($decision->intervals[$tier]);
            $sent = 0;
            $this->dueKeywords($teamId)->where('tier', $tier)->chunkById(100, function (Collection $keywords) use ($dispatcher, $decision, $tier, $limit, $unit, $nextCheckAt, &$sent, &$sentUsd, &$stopped): bool {
                $affordable = $unit > 0 ? (int) floor(round(($limit - $decision->spentUsd - $sentUsd) / $unit, 6)) : $keywords->count();
                $batch = $keywords->take(max(0, $affordable));
                if ($batch->isNotEmpty()) {
                    $startedAt = now()->startOfSecond();
                    $lastTaskId = (int) SerpTask::query()->max('id');
                    $sent += $dispatcher->dispatch($batch, $tier);
                    $accepted = SerpTask::query()->where('id', '>', $lastTaskId)
                        ->whereIn('tracked_keyword_id', $batch->modelKeys())
                        ->where('status', SerpTask::STATUS_POSTED)->where('posted_at', '>=', $startedAt);
                    $sentUsd += (float) (clone $accepted)->sum('cost_usd');
                    TrackedKeyword::query()->whereIn('id', $accepted->select('tracked_keyword_id'))->update([
                        'next_check_at' => $nextCheckAt,
                    ]);
                }
                // Keywords left out stay due and go with a later run.
                $stopped = $stopped || $batch->count() < $keywords->count();

                return ! $stopped;
            });
            Log::channel('serp')->info('SERP dispatch tier', ['team_id' => $teamId, 'tier' => $tier, 'due' => (int) ($dueByTier[$tier] ?? 0), 'dispatched' => $sent, 'next_check_at' => $nextCheckAt->toIso8601String()]);
            $this->line("{$tier}: {$sent} dispatched");
        }

        if ($stopped) {
            Log::channel('serp')->warning('SERP run stopped at the monthly budget', [
                'team_id' => $teamId,
                'spent_usd' => $decision->spentUsd,
                'sent_usd' => $sentUsd,
                'budget_usd' => $decision->budgetUsd,
            ]);
            $this->warn('Monthly SERP budget reached during the run; remaining checks stay due.');
        }
    }

    /** @return list<int> */
    private function dueTeamIds(): array
    {
        return Site::withoutGlobalScopes()->whereIn('id', $this->dueKeywords()->select('site_id'))
            ->distinct()->orderBy('team_id')->pluck('team_id')->all();
    }

    /** @return Builder<TrackedKeyword> */
    private function dueKeywords(?int $teamId = null): Builder
    {
        return TrackedKeyword::query()->onActiveSites($teamId)->where('active', true)->where('tier', '!=', 'paused')
            ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->whereDoesntHave('serpTasks', fn ($query) => $query->where('status', SerpTask::STATUS_POSTED));
    }

    private function recordBudgetInsights(BudgetDecision $decision, int $teamId): void
    {
        $month = CarbonImmutable::now('UTC')->startOfMonth();
        DB::transaction(function () use ($decision, $month, $teamId): void {
            // Lock sites so concurrent invocations cannot create duplicate monthly warnings.
            $sites = Site::query()->where('team_id', $teamId)->where('is_active', true)
                ->whereHas('trackedKeywords', fn ($query) => $query->where('active', true)->where('tier', '!=', 'paused')
                    ->where(fn ($due) => $due->whereNull('next_check_at')->orWhere('next_check_at', '<=', now())))
                ->orderBy('id')->lockForUpdate()->get();
            $existing = Insight::withoutGlobalScopes()->whereIn('site_id', $sites->modelKeys())
                ->where('type', InsightType::SERP_BUDGET_EXCEEDED->value)
                ->where('detected_at', '>=', $month)->where('detected_at', '<', $month->addMonth())
                ->pluck('site_id')->all();

            foreach ($sites as $site) {
                if (in_array($site->id, $existing, true)) {
                    continue;
                }
                Insight::create([
                    'team_id' => $site->team_id,
                    'site_id' => $site->id,
                    'site' => $site->primary_domain,
                    'type' => InsightType::SERP_BUDGET_EXCEEDED,
                    'severity' => InsightSeverity::WARNING,
                    'title' => 'Monthly SERP budget exceeded; checks suspended',
                    'payload' => ['month' => $month->format('Y-m'), 'spent_usd' => $decision->spentUsd, 'projected_usd' => $decision->projectedUsd],
                    'detected_at' => now(),
                ]);
            }
        });
    }
}
