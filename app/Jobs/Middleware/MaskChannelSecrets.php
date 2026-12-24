<?php

namespace App\Jobs\Middleware;

use App\Models\NotificationChannel;
use Closure;
use RuntimeException;
use Throwable;

/**
 * Masks the secrets of a channel in the exception of a failed delivery, before the worker logs it
 * and stores it in failed_jobs. The HTTP client quotes the URL it called, and a generic webhook
 * has its secret in the path: only the channel can recognize it.
 */
class MaskChannelSecrets
{
    public function __construct(private readonly NotificationChannel $channel) {}

    public function handle(object $job, Closure $next): void
    {
        try {
            $next($job);
        } catch (Throwable $e) {
            throw $this->mask($e);
        }
    }

    /** For a job that calls fail() itself: the exception is then stored without being thrown. */
    public function mask(Throwable $e): Throwable
    {
        return $this->quotesASecret($e)
            // Without the original as "previous": its message and trace are written too.
            ? new RuntimeException($e::class.': '.$this->channel->maskSecrets($e->getMessage()))
            : $e;
    }

    private function quotesASecret(Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($this->channel->maskSecrets($e->getMessage()) !== $e->getMessage()) {
                return true;
            }
        }

        return false;
    }
}
