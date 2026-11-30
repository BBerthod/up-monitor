<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\DomainExpiryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Iterates every active site and delegates expiry detection to DomainExpiryService.
 *
 * DESIGN
 * ──────
 * Each site is processed in isolation inside a try/catch so a single RDAP failure
 * (e.g. unsupported TLD, network timeout) cannot prevent the remaining sites from
 * being checked.
 *
 * The job runs via the 'monitors' queue so it shares the same worker pool as other
 * infrastructure-health jobs and benefits from the same retry/timeout budget.
 *
 * FREQUENCY
 * ─────────
 * Domain expiry dates change at most once (on renewal) and are only meaningful at
 * a day granularity. A daily check at 03:30 UTC is more than sufficient — avoid
 * the temptation to run this more frequently.  Scheduling is in routes/console.php.
 *
 * PACING
 * ──────
 * A pause of config('monitoring.domain_expiry.delay_ms') separates two sites so the RDAP
 * servers do not rate-limit (429) the burst. Tests set it to 0.
 *
 * CURSOR ITERATION
 * ────────────────
 * Sites are streamed via cursor() to avoid loading all rows into memory at once.
 * withoutGlobalScopes() bypasses the ScopedByTeam global scope so all teams are
 * covered in a single job run without requiring auth() context.
 */
class CheckDomainExpiry implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    // Budget for a full run: about 40 sites x (1 s pause + up to 10 s RDAP lookup + a one-off
    // 3 s bootstrap read) is ~450 s worst case, so 600 s. Must stay under the redis
    // connection's retry_after (660 s).
    public int $timeout = 600;

    public array $backoff = [60, 300];

    public function __construct()
    {
        $this->onQueue('monitors');
    }

    public function handle(DomainExpiryService $service): void
    {
        $checked = 0;
        $insights = 0;
        $failed = 0;

        $delayMs = max(0, (int) config('monitoring.domain_expiry.delay_ms', 1000));
        $first = true;

        Site::withoutGlobalScopes()
            ->active()
            ->cursor()
            ->each(function (Site $site) use ($service, $delayMs, &$first, &$checked, &$insights, &$failed): void {
                // Space the RDAP lookups out (no pause before the first site).
                if (! $first && $delayMs > 0) {
                    $this->pause($delayMs);
                }
                $first = false;

                try {
                    $insights += $service->detectForSite($site);
                    $checked++;
                } catch (Throwable $e) {
                    $failed++;
                    Log::error('CheckDomainExpiry: failed to process site', [
                        'site_id' => $site->id,
                        'primary_domain' => $site->primary_domain,
                        'error' => $e->getMessage(),
                    ]);
                    // Continue — one failing site must not abort the whole run.
                }
            });

        Log::info('CheckDomainExpiry: run complete', [
            'checked' => $checked,
            'insights' => $insights,
            'failed' => $failed,
        ]);
    }

    protected function pause(int $milliseconds): void
    {
        usleep($milliseconds * 1000);
    }

    public function failed(Throwable $e): void
    {
        Log::error('CheckDomainExpiry job failed permanently', [
            'job' => static::class,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);
    }
}
