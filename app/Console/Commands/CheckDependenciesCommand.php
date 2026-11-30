<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * One-shot readiness probe for what a queue worker needs: the database and the Redis
 * connection holding the queues. docker/entrypoint/wait-for-dependencies.sh retries it
 * before starting each worker.
 */
class CheckDependenciesCommand extends Command
{
    protected $signature = 'dependencies:check';

    protected $description = 'Check that the database and the queue Redis connection answer';

    public function handle(): int
    {
        $probes = [
            'database' => fn () => DB::connection()->getPdo(),
            'redis' => fn () => Redis::connection(config('queue.connections.redis.connection'))->ping(),
        ];

        $status = self::SUCCESS;

        foreach ($probes as $name => $probe) {
            try {
                $probe();
            } catch (Throwable $e) {
                $this->error("{$name} is not reachable: {$e->getMessage()}");
                $status = self::FAILURE;
            }
        }

        return $status;
    }
}
