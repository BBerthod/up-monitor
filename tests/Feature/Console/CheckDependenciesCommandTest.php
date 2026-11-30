<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * dependencies:check gates the start of the queue workers
 * (docker/entrypoint/wait-for-dependencies.sh): its exit code is the contract.
 */
class CheckDependenciesCommandTest extends TestCase
{
    /** Nothing listens on port 1, so a connection there is refused at once. */
    private const CLOSED_PORT = 1;

    public function test_succeeds_when_the_database_and_queue_redis_answer(): void
    {
        $this->artisan('dependencies:check')->assertExitCode(0);
    }

    public function test_fails_when_the_database_is_unreachable(): void
    {
        $connection = config('database.default');
        config(["database.connections.{$connection}.port" => self::CLOSED_PORT]);
        DB::purge($connection);

        $this->artisan('dependencies:check')
            ->expectsOutputToContain('database is not reachable')
            ->assertExitCode(1);
    }

    public function test_fails_when_the_queue_redis_connection_is_unreachable(): void
    {
        config([
            'database.redis.queue.host' => '127.0.0.1',
            'database.redis.queue.port' => self::CLOSED_PORT,
            'database.redis.queue.max_retries' => 0,
        ]);
        $this->app->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');

        $this->artisan('dependencies:check')
            ->expectsOutputToContain('redis is not reachable')
            ->assertExitCode(1);
    }
}
