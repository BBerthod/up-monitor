<?php

namespace App\Services\Serp;

use Carbon\CarbonImmutable;

interface SerpProvider
{
    public function name(): string;

    public function isConfigured(): bool;

    /**
     * Rejected requests were explicitly refused; unconfirmed ones (timeout, unreadable reply)
     * may have been accepted and billed, and are adopted at collection from their tag.
     *
     * @param  list<array{tracked_keyword_id: int, keyword: string, location_code: int, language_code: string, depth: int}>  $requests
     * @return array{accepted: list<array{tracked_keyword_id: int, provider_task_id: string, cost_usd: float, depth: int}>, rejected: list<array{tracked_keyword_id: int, reason: string}>, unconfirmed: list<array{tracked_keyword_id: int, reason: string}>}
     */
    public function post(array $requests): array;

    /** @return list<array{id: string, tag: ?string, posted_at: ?CarbonImmutable}> */
    public function readyTasks(): array;

    /** @throws SerpProviderException When the provider reports a definitive task failure. */
    public function fetch(string $providerTaskId): ?NormalizedSerp;
}
