<?php

namespace App\Jobs;

use App\Models\SerpTask;
use App\Models\TrackedKeyword;
use App\Services\Serp\SerpBudgetGuard;
use App\Services\Serp\SerpProvider;
use App\Services\Serp\SerpProviderException;
use App\Services\Serp\SerpProviderRegistry;
use App\Services\Serp\SerpResultRecorder;
use App\Services\Serp\SerpTaskDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class CollectSerpResults implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        // Scheduler locks cover dispatch only; workers must also serialize collection.
        return [(new WithoutOverlapping('collect-serp-results'))->releaseAfter(60)->expireAfter(660)];
    }

    public function handle(SerpProviderRegistry $providers, SerpResultRecorder $recorder, SerpTaskDispatcher $dispatcher, SerpBudgetGuard $guard): void
    {
        // DataForSEO keeps a task readable by id for 30 days: give up a few days before.
        SerpTask::query()->where('status', SerpTask::STATUS_POSTED)
            ->where('posted_at', '<', now()->subDays(25))
            ->update(['status' => SerpTask::STATUS_FAILED, 'error' => 'expired']);

        foreach ($providers->configuredNames() as $name) {
            try {
                $provider = $providers->resolve($name);
                if (! $provider->isConfigured()) {
                    continue;
                }
                $ready = $provider->readyTasks();
            } catch (Throwable $e) {
                Log::warning('SERP ready tasks unavailable', ['provider' => $name, 'error' => $e->getMessage()]);

                continue;
            }
            $readyIds = array_column($ready, 'id');

            // tasks_ready lists a finished task only once: a task it no longer lists (recording
            // failed after the read, or never listed) is read again by id after an hour.
            SerpTask::query()->where('provider', $name)->where('status', SerpTask::STATUS_POSTED)
                ->where(fn ($query) => $query->whereIn('provider_task_id', $readyIds)->orWhere('posted_at', '<', now()->subHour()))
                ->chunkById(100, function ($tasks) use ($provider, $recorder): void {
                    foreach ($tasks as $task) {
                        try {
                            $serp = $provider->fetch($task->provider_task_id);
                            if ($serp !== null) {
                                $recorder->record($task, $serp);
                            }
                        } catch (SerpProviderException $e) {
                            SerpTask::query()->whereKey($task->id)->where('status', SerpTask::STATUS_POSTED)
                                ->update(['status' => SerpTask::STATUS_FAILED, 'error' => Str::limit($e->getMessage(), 255, '')]);
                        } catch (Throwable $e) {
                            // Transient outages leave the task posted for the next collection pass.
                            Log::warning('SERP collection deferred', ['task_id' => $task->id, 'error' => $e->getMessage()]);
                        }
                    }
                });

            $this->adoptUnconfirmed($provider, $ready, $recorder, $dispatcher, $guard);
        }
    }

    /**
     * A POST whose reply was lost (timeout) left no ledger row, yet the provider may have run and
     * billed it: a ready task with an unknown id is matched to its keyword through the tag.
     *
     * @param  list<array{id: string, tag: ?string, posted_at: ?CarbonImmutable}>  $ready
     */
    private function adoptUnconfirmed(SerpProvider $provider, array $ready, SerpResultRecorder $recorder, SerpTaskDispatcher $dispatcher, SerpBudgetGuard $guard): void
    {
        // An id already in the ledger, under any provider, is never adopted.
        $known = SerpTask::query()->whereIn('provider_task_id', array_column($ready, 'id'))->pluck('provider_task_id')->all();
        $intervals = null;
        foreach ($ready as $entry) {
            if (in_array($entry['id'], $known, true) || ! ctype_digit((string) $entry['tag'])) {
                continue;
            }
            $postedAt = $entry['posted_at'] ?? now()->toImmutable();
            // The lost POST leaves the keyword due: a keyword checked since cannot own the task.
            $keyword = TrackedKeyword::query()->whereKey((int) $entry['tag'])->where('active', true)
                ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', $postedAt))
                ->first();
            if ($keyword === null) {
                continue;
            }

            try {
                $serp = $provider->fetch($entry['id']);
                // The tag alone could come from another client of the same account: the query must match too.
                if ($serp === null || TrackedKeyword::matchKey((string) $serp->keyword) !== TrackedKeyword::matchKey($keyword->keyword)) {
                    continue;
                }
                $intervals ??= $guard->decide()->intervals;
                $task = DB::transaction(function () use ($provider, $entry, $keyword, $postedAt, $dispatcher, $intervals): SerpTask {
                    $task = $dispatcher->adopt($provider, $entry['id'], $keyword, $postedAt);
                    // Same due date as an acknowledged POST, so the keyword is not paid for twice.
                    if (isset($intervals[$keyword->tier])) {
                        $keyword->update(['next_check_at' => $postedAt->addDays($intervals[$keyword->tier])]);
                    }

                    return $task;
                });
            } catch (Throwable $e) {
                Log::warning('SERP unconfirmed task not adopted', ['provider_task_id' => $entry['id'], 'error' => $e->getMessage()]);

                continue;
            }
            Log::info('SERP unconfirmed task adopted', ['task_id' => $task->id, 'tracked_keyword_id' => $keyword->id]);

            try {
                $recorder->record($task, $serp);
            } catch (Throwable $e) {
                // The adopted task stays posted and is read again by id on a later pass.
                Log::warning('SERP collection deferred', ['task_id' => $task->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
