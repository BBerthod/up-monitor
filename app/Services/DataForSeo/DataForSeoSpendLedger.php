<?php

namespace App\Services\DataForSeo;

use App\Models\DataForSeoSpend;
use App\Services\Serp\SerpRequestRefused;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Paid DataForSEO calls outside rank tracking: checks the team's monthly research budget before
 * the call and writes every call to the dataforseo_spends ledger with the cost the API returned.
 */
class DataForSeoSpendLedger
{
    public function __construct(private DataForSeoClient $client) {}

    public function budgetUsd(): float
    {
        return (float) config('monitoring.dataforseo.research_budget_monthly_usd', 15);
    }

    public function remainingUsd(int $teamId): float
    {
        return max(0.0, $this->budgetUsd() - DataForSeoSpend::spentThisMonth($teamId));
    }

    /**
     * POST one or more tasks in one call and record their cost. Calls of one team are serialized
     * so two runs cannot both pass the budget check with the same remaining amount.
     *
     * @param  list<array<string, mixed>>  $tasks  Request bodies, one per provider task.
     * @param  float  $estimateUsd  Highest expected cost, checked against the budget before sending.
     *
     * @throws DataForSeoBudgetExceeded Before any call when the estimate does not fit the budget.
     * @throws SerpRequestRefused When the API refused the call (nothing billed, nothing recorded).
     * @throws RuntimeException When the outcome is unknown: the estimate is recorded as spent.
     */
    public function post(int $teamId, ?int $siteId, string $endpoint, string $path, array $tasks, float $estimateUsd): PaidCall
    {
        return $this->send($teamId, $siteId, $endpoint, $path, [$tasks], $estimateUsd);
    }

    /**
     * POST each task in its own call, for live endpoints that take one task per call, under one
     * budget check for the whole estimate, and record them as one ledger row.
     *
     * @param  list<array<string, mixed>>  $tasks  Request bodies, one per provider task.
     *
     * @throws DataForSeoBudgetExceeded Before any call when the estimate does not fit the budget.
     * @throws SerpRequestRefused When the API refused a call: what earlier calls cost is recorded.
     * @throws RuntimeException When the outcome of a call is unknown: earlier costs plus that
     *                          call's share of the estimate are recorded as spent. The row is
     *                          written before each call, so a process cut mid-run leaves the
     *                          same record.
     */
    public function postEach(int $teamId, ?int $siteId, string $endpoint, string $path, array $tasks, float $estimateUsd): PaidCall
    {
        return $this->send($teamId, $siteId, $endpoint, $path, array_map(fn (array $task): array => [$task], $tasks), $estimateUsd);
    }

    /**
     * @param  list<list<array<string, mixed>>>  $calls  Tasks of each HTTP call, sent in order.
     * @return PaidCall The responses merged: every task in order, costs summed.
     */
    private function send(int $teamId, ?int $siteId, string $endpoint, string $path, array $calls, float $estimateUsd): PaidCall
    {
        $taskCount = array_sum(array_map('count', $calls));

        // The lock outlives every call of the run, each bounded by its 120 s timeout.
        return Cache::lock("dataforseo-spend:{$teamId}", 120 * count($calls))->block(60, function () use ($teamId, $siteId, $endpoint, $path, $calls, $taskCount, $estimateUsd): PaidCall {
            $spent = DataForSeoSpend::spentThisMonth($teamId);
            if ($spent + $estimateUsd > $this->budgetUsd()) {
                Log::channel('serp')->warning('DataForSEO research call refused by the monthly budget', [
                    'team_id' => $teamId, 'site_id' => $siteId, 'endpoint' => $endpoint,
                    'spent_usd' => $spent, 'estimate_usd' => $estimateUsd, 'budget_usd' => $this->budgetUsd(),
                ]);
                throw new DataForSeoBudgetExceeded('Monthly DataForSEO research budget exceeded.');
            }

            // The ledger row is written before each call and updated after it, so a process cut
            // in the middle (PHP-FPM timeout, redeploy) leaves every call already paid in the
            // budget, plus the call in flight at its share of the estimate.
            $spend = null;
            $tasks = [];
            $cost = 0.0;
            $sent = 0;
            foreach ($calls as $callTasks) {
                $share = $estimateUsd * count($callTasks) / max(1, $taskCount);
                $spend = $this->write($spend, $teamId, $siteId, $endpoint, $sent + count($callTasks), self::rowCount($tasks), $cost + $share, true);
                try {
                    // Never retried: a lost reply may hide a billed call.
                    $response = $this->client->request('post', $path, $callTasks, 120);
                } catch (SerpRequestRefused $e) {
                    // Nothing billed for this call: the row keeps only the calls before it.
                    if ($sent === 0) {
                        $spend->delete();
                    } else {
                        $this->write($spend, $teamId, $siteId, $endpoint, $sent, self::rowCount($tasks), $cost, false);
                    }
                    throw $e;
                }
                // Any other failure leaves the outcome unknown: the row keeps this call at its
                // share of the estimate.
                $tasks = [...$tasks, ...$response['tasks']];
                $cost += (float) ($response['cost'] ?? 0);
                $sent += count($callTasks);
                $spend = $this->write($spend, $teamId, $siteId, $endpoint, $sent, self::rowCount($tasks), $cost, $sent < $taskCount);
            }

            $taskIds = array_values(array_filter(array_map(fn ($task) => is_array($task) ? ($task['id'] ?? null) : null, $tasks)));
            if (count($taskIds) === 1) {
                $spend->update(['provider_task_id' => mb_substr((string) $taskIds[0], 0, 64)]);
            }

            return new PaidCall(['cost' => $cost, 'tasks' => $tasks], $spend);
        });
    }

    /** Create the run's ledger row, or update it with the run's progress. */
    private function write(?DataForSeoSpend $spend, int $teamId, ?int $siteId, string $endpoint, int $tasks, int $rows, float $costUsd, bool $estimated): DataForSeoSpend
    {
        if ($spend === null) {
            return $this->record($teamId, $siteId, $endpoint, null, $tasks, $rows, $costUsd, $estimated);
        }
        $spend->update(['tasks' => $tasks, 'row_count' => $rows, 'cost_usd' => round($costUsd, 6), 'estimated' => $estimated]);

        return $spend;
    }

    /** @param  list<mixed>  $tasks */
    private static function rowCount(array $tasks): int
    {
        $rows = 0;
        foreach ($tasks as $task) {
            $result = is_array($task) ? ($task['result'][0] ?? null) : null;
            $rows += is_array($result) && isset($result['items_count'])
                ? (int) $result['items_count'] : (int) (is_array($task) ? ($task['result_count'] ?? 0) : 0);
        }

        return $rows;
    }

    public function record(int $teamId, ?int $siteId, string $endpoint, ?string $providerTaskId, int $tasks, int $rows, float $costUsd, bool $estimated): DataForSeoSpend
    {
        return DataForSeoSpend::create([
            'team_id' => $teamId,
            'site_id' => $siteId,
            'endpoint' => $endpoint,
            'provider_task_id' => $providerTaskId === null ? null : mb_substr($providerTaskId, 0, 64),
            'tasks' => $tasks,
            'row_count' => $rows,
            'cost_usd' => round($costUsd, 6),
            'estimated' => $estimated,
            'spent_at' => now(),
        ]);
    }
}
