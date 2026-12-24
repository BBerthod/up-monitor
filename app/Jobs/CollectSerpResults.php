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
        $expired = SerpTask::query()->where('status', SerpTask::STATUS_POSTED)
            ->where('posted_at', '<', now()->subDays(25))
            ->update(['status' => SerpTask::STATUS_FAILED, 'error' => 'expired']);
        if ($expired > 0) {
            Log::channel('serp')->warning('SERP tasks expired', ['count' => $expired]);
        }

        foreach ($providers->configuredNames() as $name) {
            try {
                $provider = $providers->resolve($name);
                if (! $provider->isConfigured()) {
                    Log::channel('serp')->warning('SERP collection deferred', ['provider' => $name, 'reason' => 'not_configured']);

                    continue;
                }
            } catch (Throwable $e) {
                Log::channel('serp')->warning('SERP provider unavailable', ['provider' => $name, 'error' => $e->getMessage()]);

                continue;
            }
            try {
                $ready = $provider->readyTasks();
            } catch (Throwable $e) {
                Log::channel('serp')->warning('SERP ready tasks unavailable', ['provider' => $name, 'error' => $e->getMessage()]);
                // Discovery is optional for ledger tasks: their ids remain readable independently.
                $ready = [];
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
                            Log::channel('serp')->warning('SERP collection deferred', ['task_id' => $task->id, 'error' => $e->getMessage()]);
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
        $intervalsByTeam = [];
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
                $teamId = $keyword->site->team_id;
                $intervals = $intervalsByTeam[$teamId] ??= $guard->decide($teamId)->intervals;
                $task = DB::transaction(function () use ($provider, $entry, $keyword, $postedAt, $dispatcher, $intervals, $serp): SerpTask {
                    $task = $dispatcher->adopt($provider, $entry['id'], $keyword, $postedAt,
                        ($serp->providerMetadata['request']['resolve_poisoned_results'] ?? false) === true);
                    // Same due date as an acknowledged POST, so the keyword is not paid for twice.
                    if (isset($intervals[$keyword->tier])) {
                        $keyword->update(['next_check_at' => $postedAt->addDays($intervals[$keyword->tier])]);
                    }

                    return $task;
                });
            } catch (Throwable $e) {
                Log::channel('serp')->warning('SERP unconfirmed task not adopted', ['provider_task_id' => $entry['id'], 'error' => $e->getMessage()]);

                continue;
            }
            Log::channel('serp')->info('SERP unconfirmed task adopted', ['task_id' => $task->id, 'tracked_keyword_id' => $keyword->id]);

            try {
                $recorder->record($task, $serp);
            } catch (Throwable $e) {
                // The adopted task stays posted and is read again by id on a later pass.
                Log::channel('serp')->warning('SERP collection deferred', ['task_id' => $task->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
