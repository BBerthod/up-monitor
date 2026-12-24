<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\File;
use ReflectionClass;
use Tests\TestCase;

/**
 * retry_after must outlive the longest job timeout on every connection a worker
 * consumes, or a running job is re-reserved and fails with MaxAttemptsExceeded.
 */
class QueueRetryAfterTest extends TestCase
{
    private const MARGIN_SECONDS = 60;

    private function longestJobTimeout(): int
    {
        $max = 0;

        foreach (File::allFiles(app_path('Jobs')) as $file) {
            $class = 'App\\Jobs\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || ! $reflection->hasProperty('timeout')) {
                continue;
            }

            $default = $reflection->getProperty('timeout')->getDefaultValue();
            $max = max($max, (int) $default);
        }

        return $max;
    }

    public function test_longest_job_timeout_is_found(): void
    {
        $this->assertGreaterThanOrEqual(600, $this->longestJobTimeout());
    }

    public function test_redis_connection_retry_after_exceeds_longest_job_timeout_with_margin(): void
    {
        $this->assertGreaterThanOrEqual(
            $this->longestJobTimeout() + self::MARGIN_SECONDS,
            (int) config('queue.connections.redis.retry_after'),
        );
    }

    public function test_redis_long_connection_retry_after_exceeds_longest_job_timeout_with_margin(): void
    {
        $this->assertGreaterThanOrEqual(
            $this->longestJobTimeout() + self::MARGIN_SECONDS,
            (int) config('queue.connections.redis_long.retry_after'),
        );
    }
}
