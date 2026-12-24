<?php

namespace App\Services\DataForSeo;

use App\Services\Serp\SerpRequestRefused;
use App\Support\CircuitBreaker;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** Authenticated access to the DataForSEO v3 API, shared by every paid endpoint. */
class DataForSeoClient
{
    public const CIRCUIT = 'dataforseo';

    public function isConfigured(): bool
    {
        return trim((string) config('services.dataforseo.login')) !== ''
            && trim((string) config('services.dataforseo.password')) !== '';
    }

    /**
     * @param  string  $path  Path after /v3, for example /serp/google/organic/task_post.
     * @return array<string, mixed>
     *
     * @throws SerpRequestRefused When the API refused the call: nothing was billed.
     * @throws RuntimeException When the outcome is unknown (timeout, 5xx, unreadable body).
     */
    public function request(string $method, string $path, array $payload = [], int $timeout = 30): array
    {
        if (CircuitBreaker::isOpen(self::CIRCUIT)) {
            throw new SerpRequestRefused('DataForSEO circuit is open.');
        }

        try {
            $baseUrl = rtrim(config('services.dataforseo.base_url') ?: 'https://api.dataforseo.com', '/');
            $client = Http::withBasicAuth((string) config('services.dataforseo.login'), (string) config('services.dataforseo.password'))
                ->acceptJson()->timeout($timeout);
            $url = $baseUrl.'/v3'.$path;
            $response = $method === 'post' ? $client->post($url, $payload) : $client->get($url);
            $data = $response->json();
            $status = is_array($data) ? ($data['status_code'] ?? null) : null;
            // A 4xx answer or a 40xxx status is the API refusing the call; a timeout, a 5xx or an
            // unreadable body says nothing about what the provider did.
            if (($response->clientError() && $response->status() !== 408) || (is_int($status) && $status >= 40000 && $status < 50000)) {
                throw new SerpRequestRefused('DataForSEO API request refused.');
            }
            if (! $response->successful()) {
                throw new RuntimeException('DataForSEO HTTP request failed.');
            }
            if ($status !== 20000 || ! is_array($data['tasks'] ?? null)) {
                throw new RuntimeException('DataForSEO API request failed.');
            }
            CircuitBreaker::recordSuccess(self::CIRCUIT);

            return $data;
        } catch (Throwable $e) {
            CircuitBreaker::recordFailure(self::CIRCUIT);

            // Transport exceptions can contain authentication details in their request context.
            throw $e instanceof SerpRequestRefused
                ? new SerpRequestRefused('DataForSEO request refused.', 0, $e)
                : new RuntimeException('DataForSEO request failed.', 0, $e);
        }
    }
}
