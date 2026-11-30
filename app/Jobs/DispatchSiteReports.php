<?php

namespace App\Jobs;

use App\Enums\ReportFrequency;
use App\Models\Site;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Daily fan-out: picks every active Site due for its periodic report and
 * dispatches one SendSiteReport job per site.
 *
 * Due means last_report_sent_at is null or earlier than the current period
 * start (Monday 00:00 for weekly, 1st of month for monthly). A missed Monday
 * is therefore caught up on the next daily run. SendSiteReport is unique per
 * site+frequency so a retry or overlapping dispatch does not double-send.
 */
class DispatchSiteReports implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public array $backoff = [30, 60, 120];

    public function __construct()
    {
        $this->onQueue('notifications');
    }

    public function handle(): void
    {
        $now = Carbon::now();
        $startOfWeek = $now->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $startOfMonth = $now->copy()->startOfMonth()->startOfDay();

        Site::withoutGlobalScopes()
            ->active()
            ->where(function ($q) use ($startOfWeek, $startOfMonth) {
                $q->where(function ($q) use ($startOfWeek) {
                    $q->where('report_frequency', ReportFrequency::WEEKLY->value)
                        ->where(fn ($q) => $q
                            ->whereNull('last_report_sent_at')
                            ->orWhere('last_report_sent_at', '<', $startOfWeek));
                })->orWhere(function ($q) use ($startOfMonth) {
                    $q->where('report_frequency', ReportFrequency::MONTHLY->value)
                        ->where(fn ($q) => $q
                            ->whereNull('last_report_sent_at')
                            ->orWhere('last_report_sent_at', '<', $startOfMonth));
                });
            })
            ->chunkById(50, function ($sites) {
                foreach ($sites as $site) {
                    try {
                        SendSiteReport::dispatch($site->id, $site->report_frequency->value);
                    } catch (Throwable $e) {
                        Log::error('DispatchSiteReports: failed to dispatch for site', [
                            'site_id' => $site->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });
    }

    public function failed(Throwable $e): void
    {
        Log::error('DispatchSiteReports job failed', [
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);
    }
}
