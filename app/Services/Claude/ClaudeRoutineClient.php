<?php

namespace App\Services\Claude;

use App\DTOs\ClaudeRoutineFireResult;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Fires a Claude Code routine through its API trigger. Never throws, and never
 * retries: firing a routine is not idempotent, so the calling job owns retries.
 */
class ClaudeRoutineClient
{
    public function fire(string $routineId, string $token, string $text): ClaudeRoutineFireResult
    {
        $url = rtrim((string) config('services.claude_routines.base_url'), '/')
            .'/v1/claude_code/routines/'.$routineId.'/fire';

        try {
            $response = Http::timeout(10)
                ->withToken($token)
                ->withHeaders(['anthropic-version' => (string) config('services.claude_routines.version')])
                ->acceptJson()
                ->asJson()
                ->post($url, ['text' => $text]);
        } catch (Throwable $e) {
            return new ClaudeRoutineFireResult(
                ok: false,
                status: 0,
                error: $this->safeError($e->getMessage(), $token),
            );
        }

        if ($response->successful()) {
            $sessionUrl = $response->json('claude_code_session_url');

            return new ClaudeRoutineFireResult(
                ok: true,
                status: $response->status(),
                sessionUrl: is_string($sessionUrl) ? $sessionUrl : null,
            );
        }

        $retryAfter = $response->header('Retry-After');

        return new ClaudeRoutineFireResult(
            ok: false,
            status: $response->status(),
            retryAfterSeconds: $response->status() === 429 && is_numeric($retryAfter) ? (int) $retryAfter : null,
            error: $this->safeError('HTTP '.$response->status().': '.mb_substr($response->body(), 0, 500), $token),
        );
    }

    private function safeError(string $message, string $token): string
    {
        if ($token !== '') {
            $message = str_replace($token, SecretRedactor::MASK, $message);
        }

        return SecretRedactor::redact($message);
    }
}
