<?php

namespace App\Jobs;

use App\Enums\WarmRunStatus;
use App\Events\WarmRunProgress;
use App\Models\WarmRun;
use App\Models\WarmRunUrl;
use App\Models\WarmSite;
use App\Services\WarmingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

class RunWarmSite implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Attempts are bounded by $tries, never by a retryUntil() deadline: a deadline set at
     * dispatch counts the wait in the warming queue (one worker, runs of several minutes)
     * and the retry_after delay of an interrupted attempt, so a job that waited too long
     * failed with MaxAttemptsExceeded without ever running. Each attempt is bounded by
     * $timeout, and the run itself stops at the time budget below.
     */
    public int $tries = 2;

    public int $timeout = 600; // 10 min — covers sitemap index fetch + URL warming

    public array $backoff = [300, 3600];

    /**
     * Seconds kept in reserve before $timeout: the loop stops this early so the run is
     * finalised with what was measured instead of being killed mid-flight (a 429 sleep
     * plus a slow URL must still fit in the margin).
     */
    private const TIME_BUDGET_MARGIN_SECONDS = 30;

    public int $uniqueFor = 660; // Prevent duplicate jobs for same site (slightly > timeout)

    public function __construct(public WarmSite $warmSite)
    {
        // Use redis_long connection: retry_after=700s > $timeout=600s, preventing
        // premature requeue that would defeat ShouldBeUnique and cause duplicate warm runs.
        // Dedicated 'warming' queue keeps warm runs isolated from lighthouse audits.
        $this->onConnection('redis_long')->onQueue('warming');
    }

    public function uniqueId(): string
    {
        return (string) $this->warmSite->id;
    }

    /**
     * Wall clock in float seconds, read through Carbon so a frozen test clock (and
     * Sleep::fake(syncWithCarbon: true)) drives the time budget.
     */
    private function clock(): float
    {
        return Carbon::now()->getPreciseTimestamp(6) / 1_000_000;
    }

    public function handle(WarmingService $warmingService): void
    {
        $lock = Cache::lock("warming:{$this->warmSite->id}", 660); // Match timeout + buffer

        if (! $lock->get()) {
            return;
        }

        $warmRun = null;
        $startedAt = $this->clock();

        try {
            $warmRun = $this->startRun();

            $urls = $warmingService->resolveUrls($this->warmSite);
            $customHeaders = $this->warmSite->custom_headers ?? [];
            $timeoutSeconds = $this->warmSite->timeout_seconds ?? 10;

            if (empty($urls)) {
                $warmRun->update([
                    'status' => WarmRunStatus::FAILED,
                    'error_message' => 'No URLs resolved (sitemap empty or unreachable)',
                    'completed_at' => now(),
                ]);
                $this->warmSite->update(['last_warmed_at' => now()]);

                return;
            }

            $hits = 0;
            $misses = 0;
            $errors = 0;
            $totalResponseMs = 0;
            $consecutiveErrors = 0;
            $errorMessage = null;
            $urlBatch = [];
            $urlCount = count($urls);
            $budgetNote = null;
            $warmedOk = [];
            $deadline = $startedAt + max(1, $this->timeout - self::TIME_BUDGET_MARGIN_SECONDS);

            foreach ($urls as $index => $url) {
                // usleep(1s) per URL + sleep(5) on 429 push big sitemaps (300-500 URLs)
                // past $timeout: stop cleanly before it and keep the partial results.
                if ($this->clock() >= $deadline) {
                    $budgetNote = "Stopped at time budget: warmed {$index} of {$urlCount} URLs.";
                    Log::warning('RunWarmSite: time budget reached, finalising partial run', [
                        'warm_site_id' => $this->warmSite->id,
                        'warmed' => $index,
                        'total' => $urlCount,
                    ]);
                    break;
                }

                if ($index > 0) {
                    Sleep::usleep(1_000_000);
                }

                $result = $warmingService->warmUrl($url, $customHeaders, $timeoutSeconds);

                $totalResponseMs += $result->responseTimeMs;

                if (! $result->isError()) {
                    $warmedOk[] = $url;
                }

                if ($result->isError()) {
                    $errors++;
                    $consecutiveErrors++;
                } elseif ($result->isHit()) {
                    $hits++;
                    $consecutiveErrors = 0;
                } else {
                    $misses++;
                    $consecutiveErrors = 0;
                }

                $urlBatch[] = [
                    'warm_run_id' => $warmRun->id,
                    'url' => $result->url,
                    'status_code' => $result->statusCode,
                    'cache_status' => $result->cacheStatus,
                    'response_time_ms' => $result->responseTimeMs,
                    'error_message' => $result->errorMessage,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if ($result->statusCode === 429) {
                    Sleep::sleep(5);
                }

                if ($consecutiveErrors >= 3) {
                    $errorMessage = "Stopped early: 3 consecutive errors. Last error: {$result->errorMessage}";
                    break;
                }

                if (($index + 1) % 5 === 0 || $index === $urlCount - 1) {
                    WarmRunProgress::dispatch(
                        $this->warmSite->team_id,
                        $this->warmSite->id,
                        $warmRun->id,
                        $index + 1,
                        $urlCount,
                        $hits,
                        $misses,
                        $errors,
                    );
                }
            }

            if (! empty($urlBatch)) {
                WarmRunUrl::insert($urlBatch);
            }

            // A run stopped for consecutive errors means the site is failing: a cache
            // verification would only add noise.
            [$verifyTotal, $verifyHit] = $errorMessage === null
                ? $this->verifyCache($warmingService, $warmedOk, $customHeaders, $timeoutSeconds, $deadline)
                : [null, null];

            $total = $hits + $misses + $errors;
            $avgResponseMs = $total > 0 ? (int) round($totalResponseMs / $total) : 0;

            $warmRun->update([
                'urls_total' => $total,
                'urls_hit' => $hits,
                'urls_miss' => $misses,
                'urls_error' => $errors,
                'avg_response_ms' => $avgResponseMs,
                'verify_total' => $verifyTotal,
                'verify_hit' => $verifyHit,
                'status' => $errorMessage ? WarmRunStatus::FAILED : WarmRunStatus::COMPLETED,
                'error_message' => $errorMessage ?? $budgetNote,
                'completed_at' => now(),
            ]);

            WarmRunProgress::dispatch(
                $this->warmSite->team_id,
                $this->warmSite->id,
                $warmRun->id,
                count($urls),
                count($urls),
                $hits,
                $misses,
                $errors,
                true,
            );

            $this->warmSite->update(['last_warmed_at' => now()]);

            if ($errorMessage) {
                app(\App\Services\NotificationService::class)->notifyWarmingFailed($this->warmSite, $warmRun);
            } else {
                // A successful run resolves any open WARMING_DISABLED insight, whether
                // it completed because the site was reactivated or via a manual
                // "Warm Now" while still disabled (warmNow() does not gate on is_active).
                app(\App\Services\NotificationService::class)->resolveWarmingDisabled($this->warmSite);
            }
        } catch (\Throwable $e) {
            if ($warmRun) {
                $warmRun->update([
                    'status' => WarmRunStatus::FAILED,
                    'error_message' => 'Job exception: '.$e->getMessage(),
                    'completed_at' => now(),
                ]);
            }

            Log::error('RunWarmSite: unexpected exception', [
                'warm_site_id' => $this->warmSite->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        } finally {
            $lock->release();
        }
    }

    /**
     * Open the run for this attempt. A run still RUNNING for the site was left by an
     * attempt that was interrupted (worker killed, container restarted): holding the
     * warming lock proves no attempt is alive, so the run is restarted from scratch
     * instead of being left "running" next to a new one.
     */
    private function startRun(): WarmRun
    {
        $fresh = [
            'status' => WarmRunStatus::RUNNING,
            'urls_total' => 0,
            'urls_hit' => 0,
            'urls_miss' => 0,
            'urls_error' => 0,
            'avg_response_ms' => 0,
            'verify_total' => null,
            'verify_hit' => null,
            'error_message' => null,
            'started_at' => now(),
            'completed_at' => null,
        ];

        $orphan = WarmRun::where('warm_site_id', $this->warmSite->id)
            ->where('status', WarmRunStatus::RUNNING)
            ->latest('id')
            ->first();

        if ($orphan === null) {
            return WarmRun::create(['warm_site_id' => $this->warmSite->id] + $fresh);
        }

        Log::info('RunWarmSite: resuming a run left by an interrupted attempt', [
            'warm_site_id' => $this->warmSite->id,
            'warm_run_id' => $orphan->id,
        ]);

        // An attempt killed during the verification pass has already stored its URLs.
        $orphan->urls()->delete();
        $orphan->update($fresh);

        return $orphan;
    }

    /**
     * Verification pass: re-request a random sample (min(10, warmed URLs)) of the URLs
     * warmed without error in this run and classify each response with the same
     * detectCacheStatus(). The first access of a URL is EXPIRED/MISS by construction,
     * so only this second access says whether the CDN really serves the page from cache.
     *
     * Stops at $deadline (the time budget shared with the main loop): the pass is then
     * partial, or skipped when no time is left. Responses in error are not counted.
     *
     * @param  list<string>  $warmedOk
     * @param  array<string, string>  $customHeaders
     * @return array{0: int|null, 1: int|null} [verify_total, verify_hit], nulls when nothing was verified
     */
    private function verifyCache(WarmingService $warmingService, array $warmedOk, array $customHeaders, int $timeoutSeconds, float $deadline): array
    {
        if ($warmedOk === []) {
            return [null, null];
        }

        shuffle($warmedOk);
        $sample = array_slice($warmedOk, 0, min(10, count($warmedOk)));

        $total = 0;
        $hit = 0;

        foreach ($sample as $i => $url) {
            if ($this->clock() >= $deadline) {
                break;
            }

            if ($i > 0) {
                Sleep::usleep(1_000_000);
            }

            $result = $warmingService->warmUrl($url, $customHeaders, $timeoutSeconds);

            if ($result->isError()) {
                continue;
            }

            $total++;

            if ($result->isHit()) {
                $hit++;
            }
        }

        return $total > 0 ? [$total, $hit] : [null, null];
    }

    /**
     * Called once, when the last attempt is spent. A run is closed exactly once and
     * nothing is duplicated:
     *  - every attempt interrupted before finishing (MaxAttemptsExceeded: worker killed,
     *    container restarted) is an infrastructure stop, not a site failure: the orphan
     *    run is closed as failed, without a warming-failure notification;
     *  - otherwise (exception from handle(), attempt timed out) the run of the last
     *    attempt is the failed run and is the one notified; a new run is only created
     *    when the attempt failed before opening one.
     */
    public function failed(Throwable $e): void
    {
        $interrupted = $e instanceof MaxAttemptsExceededException;

        Log::log($interrupted ? 'warning' : 'error', 'RunWarmSite job failed', [
            'warm_site_id' => $this->warmSite->id,
            'warm_site_name' => $this->warmSite->name,
            'error' => $e->getMessage(),
        ]);

        try {
            $run = WarmRun::where('warm_site_id', $this->warmSite->id)->latest('id')->first();

            if ($interrupted) {
                if ($run?->status === WarmRunStatus::RUNNING) {
                    $run->update([
                        'status' => WarmRunStatus::FAILED,
                        'error_message' => 'Interrupted: every attempt was stopped before finishing (worker restarted).',
                        'completed_at' => now(),
                    ]);
                }

                return;
            }

            if ($run === null || $run->status === WarmRunStatus::COMPLETED) {
                $run = WarmRun::create([
                    'warm_site_id' => $this->warmSite->id,
                    'status' => WarmRunStatus::FAILED,
                    'error_message' => $e->getMessage(),
                    'started_at' => now(),
                    'completed_at' => now(),
                ]);
            } elseif ($run->status === WarmRunStatus::RUNNING) {
                $run->update([
                    'status' => WarmRunStatus::FAILED,
                    'error_message' => $e->getMessage(),
                    'completed_at' => now(),
                ]);
            }

            app(\App\Services\NotificationService::class)->notifyWarmingFailed($this->warmSite, $run);
        } catch (\Throwable $notifyError) {
            Log::error('RunWarmSite: failed to send failure notification', [
                'error' => $notifyError->getMessage(),
            ]);
        }
    }
}
