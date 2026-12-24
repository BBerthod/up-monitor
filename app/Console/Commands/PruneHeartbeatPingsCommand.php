<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\HeartbeatPing;
use Illuminate\Console\Command;

/**
 * Drops heartbeat pings older than the retention window.
 *
 * A job pinging every minute writes half a million rows a year, and only the
 * recent ones feed the page and the backup size baseline.
 */
class PruneHeartbeatPingsCommand extends Command
{
    protected $signature = 'heartbeats:prune-pings';

    protected $description = 'Delete heartbeat pings older than the retention window.';

    public function handle(): int
    {
        $days = max(1, (int) config('monitoring.heartbeats.ping_retention_days', 90));

        $deleted = HeartbeatPing::query()
            ->where('created_at', '<', now()->subDays($days))
            ->delete();

        $this->info("Pruned {$deleted} heartbeat ping(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
