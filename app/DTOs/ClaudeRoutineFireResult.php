<?php

namespace App\DTOs;

final readonly class ClaudeRoutineFireResult
{
    public function __construct(
        public bool $ok,
        public int $status, // 0 = network error
        public ?string $sessionUrl = null,
        public ?int $retryAfterSeconds = null,
        public ?string $error = null,
    ) {}

    public function isRetryable(): bool
    {
        return $this->status === 0 || $this->status >= 500;
    }
}
