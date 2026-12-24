<?php

namespace App\Services\DataForSeo;

use App\Models\DataForSeoSpend;
use App\Models\SerpTask;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Every DataForSEO spending of a team for one UTC month: rank tracking and research calls. */
class DataForSeoSpendReport
{
    public function __construct(private DataForSeoSpendLedger $ledger) {}

    /** @return array<string, mixed> */
    public function summary(int $teamId, CarbonImmutable $month): array
    {
        $from = $month->utc()->startOfMonth();
        $research = (float) DataForSeoSpend::query()->inMonth($from)->where('team_id', $teamId)->sum('cost_usd');
        $tracking = (float) SerpTask::query()->spentBetween($from, $from->addMonth())->where('team_id', $teamId)->sum('cost_usd');
        $byEndpoint = DataForSeoSpend::query()->inMonth($from)->where('team_id', $teamId)
            ->select('endpoint')->selectRaw('COUNT(*) AS calls, SUM(tasks) AS tasks, SUM(row_count) AS row_count, SUM(cost_usd) AS cost_usd')
            ->groupBy('endpoint')->orderBy('endpoint')->toBase()->get()
            ->map(fn (object $row): array => [
                'endpoint' => $row->endpoint,
                'calls' => (int) $row->calls,
                'tasks' => (int) $row->tasks,
                'rows' => (int) $row->row_count,
                'cost_usd' => $this->money((float) $row->cost_usd),
            ])->all();
        $researchBudget = $this->ledger->budgetUsd();

        return [
            'month' => $from->format('Y-m'),
            'research' => [
                'budget_usd' => $this->money($researchBudget),
                'spent_usd' => $this->money($research),
                'remaining_usd' => $this->money(max(0.0, $researchBudget - $research)),
                'by_endpoint' => $byEndpoint,
            ],
            'serp_tracking' => [
                'budget_usd' => $this->money((float) config('monitoring.keyword_serp.budget_monthly_usd', 7)),
                'spent_usd' => $this->money($tracking),
            ],
            'total_spent_usd' => $this->money($research + $tracking),
        ];
    }

    /** @return LengthAwarePaginator<int, DataForSeoSpend> */
    public function rows(int $teamId, CarbonImmutable $month, int $perPage): LengthAwarePaginator
    {
        return DataForSeoSpend::query()->inMonth($month)->where('team_id', $teamId)
            ->orderByDesc('spent_at')->orderByDesc('id')->paginate($perPage);
    }

    private function money(float $amount): string
    {
        return number_format($amount, 6, '.', '');
    }
}
