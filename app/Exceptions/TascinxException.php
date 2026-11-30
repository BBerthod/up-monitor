<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Raised when Tascinx is unreachable, refuses the key, or a tool call fails.
 *
 * Like the Vikunja integration, the board is a convenience, not a dependency of
 * monitoring: callers catch this at the service boundary and try again on the
 * next sweep. The message only ever carries the HTTP status and the error code,
 * never the service key nor the response body.
 *
 * The exception code is the HTTP status when there was one, 0 otherwise.
 */
class TascinxException extends RuntimeException
{
    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?string $errorCode = null,
        private readonly bool $rateLimited = false,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * True on HTTP 429 or a `rate_limited` tool refusal (write cap reached):
     * the caller must back off, not retry right away.
     */
    public function isRateLimited(): bool
    {
        return $this->rateLimited;
    }

    /** Machine-readable code from Tascinx (`not_found`, `forbidden`, `unauthorized`…), when it sent one. */
    public function errorCode(): ?string
    {
        return $this->errorCode;
    }
}
