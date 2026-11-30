<?php

namespace App\Services\Serp;

use App\Support\CircuitBreaker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class DataForSeoProvider implements SerpProvider
{
    public function name(): string
    {
        return 'dataforseo';
    }

    public function isConfigured(): bool
    {
        return trim((string) config('services.dataforseo.login')) !== ''
            && trim((string) config('services.dataforseo.password')) !== '';
    }

    public function post(array $requests): array
    {
        $result = ['accepted' => [], 'rejected' => [], 'unconfirmed' => []];

        if (! $this->isConfigured()) {
            return $result;
        }

        foreach (array_chunk($requests, 100) as $chunk) {
            $payload = array_map(fn (array $request): array => [
                'keyword' => $request['keyword'],
                'location_code' => $request['location_code'],
                'language_code' => $request['language_code'],
                'device' => 'desktop',
                'depth' => $request['depth'],
                'tag' => (string) $request['tracked_keyword_id'],
            ], $chunk);

            try {
                // Never retry paid POSTs automatically: a timeout may hide an accepted task.
                $response = $this->request('post', '/task_post', $payload);
            } catch (Throwable $e) {
                // Keep earlier accepted tasks in the ledger when a later batch fails. Only a refusal
                // proves nothing was billed: a timeout may hide accepted tasks, adopted at collection.
                $outcome = $e instanceof SerpRequestRefused ? 'rejected' : 'unconfirmed';
                foreach ($chunk as $request) {
                    $result[$outcome][] = ['tracked_keyword_id' => $request['tracked_keyword_id'], 'reason' => $e->getMessage()];
                }

                continue;
            }

            $tasksByTag = [];
            foreach ($response['tasks'] ?? [] as $task) {
                $tasksByTag[(string) ($task['data']['tag'] ?? '')] = $task;
            }

            foreach ($chunk as $request) {
                $task = $tasksByTag[(string) $request['tracked_keyword_id']] ?? [];
                if (($task['status_code'] ?? null) === 20100 && ! empty($task['id']) && isset($task['cost'])) {
                    $result['accepted'][] = [
                        'tracked_keyword_id' => $request['tracked_keyword_id'],
                        'provider_task_id' => (string) $task['id'],
                        'cost_usd' => (float) $task['cost'],
                        'depth' => $request['depth'],
                    ];
                } elseif ($task === [] || ($task['status_code'] ?? null) === 20100) {
                    // Missing from the reply, or created without a usable id or cost: possibly billed.
                    $result['unconfirmed'][] = [
                        'tracked_keyword_id' => $request['tracked_keyword_id'],
                        'reason' => 'Missing or invalid task acknowledgement',
                    ];
                } else {
                    $result['rejected'][] = [
                        'tracked_keyword_id' => $request['tracked_keyword_id'],
                        'reason' => (string) ($task['status_message'] ?? 'Missing or invalid task acknowledgement'),
                    ];
                }
            }
        }

        return $result;
    }

    public function readyTasks(): array
    {
        if (! $this->isConfigured()) {
            return [];
        }

        $response = $this->request('get', '/tasks_ready');
        $tasks = [];
        foreach ($response['tasks'] ?? [] as $task) {
            if (($task['status_code'] ?? null) !== 20000) {
                throw new RuntimeException('DataForSEO ready tasks unavailable.');
            }
            foreach ($task['result'] ?? [] as $ready) {
                $id = (string) $ready['id'];
                $postedAt = $ready['date_posted'] ?? null;
                $tasks[$id] = [
                    'id' => $id,
                    'tag' => isset($ready['tag']) ? (string) $ready['tag'] : null,
                    'posted_at' => is_string($postedAt) ? rescue(fn (): CarbonImmutable => CarbonImmutable::parse($postedAt)->utc(), null, false) : null,
                ];
            }
        }

        return array_values($tasks);
    }

    public function fetch(string $providerTaskId): ?NormalizedSerp
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $response = $this->request('get', '/task_get/advanced/'.rawurlencode($providerTaskId));
        $task = $response['tasks'][0] ?? [];
        $status = $task['status_code'] ?? null;
        if ($status === 40602) {
            return null;
        }
        if ($status !== 20000) {
            if (is_int($status) && $status >= 40000 && $status < 50000) {
                throw new SerpProviderException((string) ($task['status_message'] ?? 'DataForSEO task failed'));
            }

            throw new RuntimeException('DataForSEO task temporarily unavailable.');
        }

        $serp = $task['result'][0] ?? null;
        if (! is_array($serp) || empty($serp['datetime']) || ! array_key_exists('items', $serp)) {
            throw new RuntimeException('Invalid DataForSEO result.');
        }

        $items = [];
        $references = [];
        foreach ($serp['items'] ?? [] as $item) {
            $type = (string) $item['type'];
            $places = $type === 'hotels_pack'
                ? array_values(array_filter($item['items'] ?? [], fn ($place): bool => is_array($place) && ($place['type'] ?? null) === 'hotels_pack_element'))
                : [];
            if ($places !== []) {
                // Mobile local block: one local_pack entry per place, ranked in display order.
                foreach ($places as $index => $place) {
                    $items[] = $this->localPackItem($place, (int) ($item['rank_absolute'] ?? 0), $index + 1);
                }

                continue;
            }
            if ($type === 'local_pack') {
                $items[] = $this->localPackItem($item, (int) ($item['rank_absolute'] ?? 0), (int) ($item['rank_group'] ?? 0));

                continue;
            }

            $domain = (string) ($item['domain'] ?? '');
            $url = $item['url'] ?? null;
            if ($type === 'organic') {
                [$domain, $url] = $this->unwrapGoogleLink($domain, $url, $item['breadcrumb'] ?? null);
            } elseif ($type === 'knowledge_graph' && is_string($url)) {
                $domain = (string) (parse_url($url, PHP_URL_HOST) ?: $domain);
            }
            $items[] = [
                'rank_absolute' => (int) ($item['rank_absolute'] ?? 0),
                'rank_group' => (int) ($item['rank_group'] ?? 0),
                'type' => $type,
                'domain' => $domain,
                'url' => $url,
                'title' => $item['title'] ?? null,
                'name' => $type === 'organic' ? ($item['website_name'] ?? null) : null,
            ];
            if ($type === 'ai_overview') {
                foreach ($item['items'] ?? [] as $element) {
                    foreach ($element['references'] ?? [] as $reference) {
                        [$referenceDomain, $referenceUrl] = $this->unwrapGoogleLink((string) ($reference['domain'] ?? ''), $reference['url'] ?? null, $reference['breadcrumb'] ?? null);
                        $references[] = ['domain' => $referenceDomain, 'url' => $referenceUrl];
                    }
                }
            }
        }

        return new NormalizedSerp(CarbonImmutable::parse($serp['datetime'])->utc(), $items, $references,
            is_string($serp['keyword'] ?? null) ? $serp['keyword'] : null);
    }

    /** @return array{rank_absolute: int, rank_group: int, type: string, domain: string, url: ?string, title: ?string, name: ?string} */
    private function localPackItem(array $place, int $rankAbsolute, int $rankGroup): array
    {
        $domain = (string) ($place['domain'] ?? '');
        $url = $place['url'] ?? null;

        return [
            'rank_absolute' => $rankAbsolute,
            'rank_group' => $rankGroup,
            'type' => 'local_pack',
            'domain' => $this->isGoogleDomain($domain) ? '' : $domain,
            'url' => $this->isGoogleGoto($url) ? null : $url,
            'title' => $place['title'] ?? null,
            'name' => $place['title'] ?? null,
        ];
    }

    /**
     * Google wraps many links in google.com/goto; the real site is then only in the breadcrumb.
     *
     * @return array{string, ?string}
     */
    private function unwrapGoogleLink(string $domain, mixed $url, mixed $breadcrumb): array
    {
        $url = is_string($url) ? $url : null;
        if (! $this->isGoogleDomain($domain) && ! $this->isGoogleGoto($url)) {
            return [$domain, $url];
        }
        if (is_string($breadcrumb) && preg_match('#^https?://([^\s/›]+)#iu', trim($breadcrumb), $match) === 1) {
            $domain = $match[1];
        }

        return [$domain, $this->isGoogleGoto($url) ? null : $url];
    }

    private function isGoogleDomain(string $domain): bool
    {
        return in_array(strtolower(trim($domain)), ['google.com', 'www.google.com'], true);
    }

    private function isGoogleGoto(mixed $url): bool
    {
        return is_string($url) && str_contains(strtolower($url), 'google.com/goto');
    }

    /** @return array<string, mixed> */
    private function request(string $method, string $path, array $payload = []): array
    {
        if (CircuitBreaker::isOpen($this->name())) {
            throw new SerpRequestRefused('DataForSEO circuit is open.');
        }

        try {
            $baseUrl = rtrim(config('services.dataforseo.base_url') ?: 'https://api.dataforseo.com', '/');
            $client = Http::withBasicAuth((string) config('services.dataforseo.login'), (string) config('services.dataforseo.password'))
                ->acceptJson()->timeout(30);
            $url = $baseUrl.'/v3/serp/google/organic'.$path;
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
            CircuitBreaker::recordSuccess($this->name());

            return $data;
        } catch (Throwable $e) {
            CircuitBreaker::recordFailure($this->name());

            // Transport exceptions can contain authentication details in their request context.
            throw $e instanceof SerpRequestRefused
                ? new SerpRequestRefused('DataForSEO request refused.', 0, $e)
                : new RuntimeException('DataForSEO request failed.', 0, $e);
        }
    }
}
