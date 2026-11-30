<?php

namespace App\Jobs;

use App\Models\ContainerEvent;
use App\Models\ContainerMetric;
use App\Models\ServerContainer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class PruneContainerData implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public function handle(): void
    {
        $this->pruneMetrics();
        $this->pruneEvents();
        $this->pruneRemovedContainers();
    }

    public function failed(Throwable $e): void
    {
        Log::error('PruneContainerData job failed', [
            'error' => $e->getMessage(),
        ]);
    }

    private function pruneMetrics(): void
    {
        $retentionDays = (int) config('monitoring.container_metrics_retention_days', 30);
        $cutoff = now()->subDays($retentionDays);
        $total = 0;

        do {
            $deleted = ContainerMetric::where('captured_at', '<', $cutoff)
                ->limit(1000)
                ->delete();

            $total += $deleted;
        } while ($deleted > 0);

        if ($total > 0) {
            Log::info('PruneContainerData: deleted old container metrics', [
                'count' => $total,
                'retention_days' => $retentionDays,
            ]);
        }
    }

    private function pruneEvents(): void
    {
        $retentionDays = (int) config('monitoring.container_events_retention_days', 90);
        $cutoff = now()->subDays($retentionDays);
        $total = 0;

        do {
            $deleted = ContainerEvent::where('occurred_at', '<', $cutoff)
                ->limit(1000)
                ->delete();

            $total += $deleted;
        } while ($deleted > 0);

        if ($total > 0) {
            Log::info('PruneContainerData: deleted old container events', [
                'count' => $total,
                'retention_days' => $retentionDays,
            ]);
        }
    }

    private function pruneRemovedContainers(): void
    {
        $retentionDays = (int) config('monitoring.container_removed_retention_days', 7);
        $cutoff = now()->subDays($retentionDays);
        $total = 0;

        do {
            $deleted = ServerContainer::whereNotNull('removed_at')
                ->where('removed_at', '<', $cutoff)
                ->limit(1000)
                ->delete();

            $total += $deleted;
        } while ($deleted > 0);

        if ($total > 0) {
            Log::info('PruneContainerData: deleted removed server containers', [
                'count' => $total,
                'retention_days' => $retentionDays,
            ]);
        }
    }
}
