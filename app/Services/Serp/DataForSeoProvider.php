<?php

namespace App\Services\Serp;

use App\Services\DataForSeo\DataForSeoClient;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

class DataForSeoProvider implements SerpProvider
{
    public function __construct(private DataForSeoClient $client) {}

    public function name(): string
    {
        return 'dataforseo';
    }

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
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
                'resolve_poisoned_results' => true,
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

        return $this->normalizeTask($task, $providerTaskId);
    }

    /**
     * Normalizes one successful advanced task, from the queue (task_get) or from a live call.
     *
     * @param  array<string, mixed>  $task
     *
     * @throws RuntimeException When the task carries no usable result.
     */
    public function normalizeTask(array $task, string $providerTaskId): NormalizedSerp
    {
        $serp = $task['result'][0] ?? null;
        if (! is_array($serp) || empty($serp['datetime']) || ! array_key_exists('items', $serp)) {
            throw new RuntimeException('Invalid DataForSEO result.');
        }

        $items = [];
        $details = $this->details($serp['items'] ?? []);
        // Every AI Overview source, block-level and per element, decides whether it cites us.
        $references = array_map(fn (array $reference): array => ['domain' => $reference['domain'], 'url' => $reference['url']], $details['ai_overview_references']);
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
        }

        return new NormalizedSerp(CarbonImmutable::parse($serp['datetime'])->utc(), $items, $references,
            is_string($serp['keyword'] ?? null) ? $serp['keyword'] : null,
            $this->metadata($task, $serp, $providerTaskId), $details);
    }

    /**
     * Content of the feature blocks that serp_results cannot hold: the sources the AI Overview
     * cites, the "People also ask" questions, and the elements of the video and shopping blocks.
     *
     * @param  array<int, mixed>  $items
     * @return array{ai_overview_references: list<array<string, mixed>>, people_also_ask: list<array<string, mixed>>, videos: list<array<string, mixed>>, shopping: list<array<string, mixed>>}
     */
    private function details(array $items): array
    {
        $details = ['ai_overview_references' => [], 'people_also_ask' => [], 'videos' => [], 'shopping' => []];
        $seenReferences = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $type = (string) ($item['type'] ?? '');
            $rank = (int) ($item['rank_absolute'] ?? 0);
            $elements = array_values(array_filter(is_array($item['items'] ?? null) ? $item['items'] : [], 'is_array'));
            if ($type === 'ai_overview') {
                $references = is_array($item['references'] ?? null) ? $item['references'] : [];
                foreach ($elements as $element) {
                    array_push($references, ...(is_array($element['references'] ?? null) ? array_values($element['references']) : []));
                }
                foreach ($references as $reference) {
                    if (! is_array($reference)) {
                        continue;
                    }
                    [$domain, $url] = $this->unwrapGoogleLink((string) ($reference['domain'] ?? ''), $reference['url'] ?? null, $reference['breadcrumb'] ?? null);
                    $key = $url ?? $domain;
                    if ($key === '' || isset($seenReferences[$key])) {
                        continue;
                    }
                    $seenReferences[$key] = true;
                    $details['ai_overview_references'][] = ['domain' => $domain, 'url' => $url,
                        'title' => $this->text($reference['title'] ?? null), 'source' => $this->text($reference['source'] ?? null)];
                }
            } elseif ($type === 'people_also_ask') {
                foreach ($elements as $element) {
                    $question = $this->text($element['title'] ?? null);
                    if ($question === null) {
                        continue;
                    }
                    $answer = is_array($element['expanded_element'][0] ?? null) ? $element['expanded_element'][0] : [];
                    $details['people_also_ask'][] = ['question' => $question, 'rank_absolute' => $rank,
                        'url' => $this->text($answer['url'] ?? null), 'domain' => $this->text($answer['domain'] ?? null), 'title' => $this->text($answer['title'] ?? null)];
                }
            } elseif (in_array($type, ['video', 'short_videos'], true)) {
                foreach ($elements as $element) {
                    $details['videos'][] = ['block' => $type, 'rank_absolute' => $rank, 'title' => $this->text($element['title'] ?? null),
                        'url' => $this->text($element['url'] ?? null), 'domain' => $this->host($element),
                        'source' => $this->text($element['source'] ?? null), 'timestamp' => $this->text($element['timestamp'] ?? null)];
                }
            } elseif (in_array($type, ['popular_products', 'shopping'], true)) {
                foreach ($elements as $element) {
                    $price = is_array($element['price'] ?? null) ? $element['price'] : [];
                    $details['shopping'][] = ['block' => $type, 'rank_absolute' => $rank, 'title' => $this->text($element['title'] ?? null),
                        'url' => $this->text($element['url'] ?? null), 'domain' => $this->host($element),
                        'seller' => $this->text($element['seller'] ?? $element['source'] ?? null),
                        'price' => is_numeric($price['current'] ?? null) ? (float) $price['current'] : null,
                        'currency' => $this->text($price['currency'] ?? null)];
                }
            }
        }

        return $details;
    }

    /** Provider text, bounded so one oversized block cannot bloat the snapshot. */
    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr($value, 0, 2048) : null;
    }

    /** @param  array<string, mixed>  $element */
    private function host(array $element): ?string
    {
        $domain = $this->text($element['domain'] ?? null);
        if ($domain === null && is_string($element['url'] ?? null)) {
            $domain = parse_url($element['url'], PHP_URL_HOST) ?: null;
        }

        return $domain === null ? null : strtolower($domain);
    }

    /** Only diagnostic fields: never persist an arbitrary provider payload or credentials. */
    private function metadata(array $task, array $serp, string $taskId): array
    {
        $select = static function (array $source, array $keys): array {
            return array_filter(array_intersect_key($source, array_flip($keys)),
                static fn ($value): bool => is_scalar($value) || $value === null);
        };
        $parameters = ['keyword', 'tag', 'depth', 'resolve_poisoned_results', 'location_code', 'location_name', 'language_code', 'language_name', 'device', 'os', 'se_domain'];
        $counts = [];
        $fromWeb = [];
        foreach ($serp['items'] ?? [] as $item) {
            $type = (string) ($item['type'] ?? 'unknown');
            $counts[$type] = ($counts[$type] ?? 0) + 1;
            if ($type === 'organic' && is_array($item['checks'] ?? null) && in_array('from_web', $item['checks'], true)) {
                $fromWeb[] = ['rank_absolute' => (int) ($item['rank_absolute'] ?? 0), 'rank_group' => (int) ($item['rank_group'] ?? 0)];
            }
        }

        return [
            'provider_task_id' => $taskId,
            'request_source' => 'provider_task_data',
            'request' => $select(is_array($task['data'] ?? null) ? $task['data'] : [], $parameters),
            'response' => $select($serp, [...$parameters, 'check_url', 'datetime', 'items_count', 'se_results_count']),
            'items_by_type' => $counts,
            'from_web' => $fromWeb,
        ];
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
        return $this->client->request($method, '/serp/google/organic'.$path, $payload);
    }
}
