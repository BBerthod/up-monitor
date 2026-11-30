<?php

namespace App\Services\Seo;

use App\Models\Site;
use App\Models\UrlBacklinkSnapshot;
use App\Services\KpiCollector;
use App\Support\CircuitBreaker;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class BingBacklinkCollector
{
    public function __construct(private readonly TrackedPages $pages, private readonly KpiCollector $kpiCollector) {}

    public function collect(Site $site): int
    {
        $apiKey = config('services.bing.api_key');
        $key = 'bing-backlinks:'.$site->id;
        if (empty($apiKey) || empty($site->bing_url) || CircuitBreaker::isOpen($key)) {
            return 0;
        }
        $siteUrl = $this->kpiCollector->bingApiSiteUrl($site->bing_url);
        $urls = $this->pages->forSite($site);
        if ($siteUrl === null || $urls->isEmpty()) {
            return 0;
        }

        $params = ['apikey' => $apiKey, 'siteUrl' => $siteUrl];
        $counts = [];
        for ($page = 0; $page < 20; $page++) {
            $rows = $this->request($key, 'GetLinkCounts', $params + ['page' => $page]);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $url = TrackedPages::normalize((string) ($row['Url'] ?? ''));
                if ($url !== null) {
                    $counts[$url] = max($counts[$url] ?? 0, max(0, (int) ($row['Count'] ?? 0)));
                }
            }
        }

        $written = 0;
        foreach ($urls as $url) {
            $sample = null;
            if ($written < 50) {
                $rows = $this->request($key, 'GetUrlLinks', $params + ['link' => $url, 'page' => 0]);
                $sample = [];
                foreach ($rows as $row) {
                    $source = $row['SourceUrl'] ?? $row['Url'] ?? null;
                    if (! is_string($source) || $source === '') {
                        continue;
                    }
                    $sample[] = ['source_url' => $source, 'anchor_text' => (string) ($row['AnchorText'] ?? '')];
                    if (count($sample) === 20) {
                        break;
                    }
                }
            }
            UrlBacklinkSnapshot::create([
                'site_id' => $site->id, 'url' => $url, 'url_hash' => hash('sha256', $url),
                'link_count' => $counts[$url] ?? 0, 'sample' => $sample, 'captured_at' => now(),
            ]);
            $written++;
        }

        return $written;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array<string, mixed>>
     */
    private function request(string $key, string $method, array $params): array
    {
        try {
            $response = Http::timeout(30)->get(KpiCollector::BING_API_BASE.'/'.$method, $params)->throw();
            $rows = $this->rows($response->json());
            CircuitBreaker::recordSuccess($key);

            return $rows;
        } catch (Throwable $e) {
            CircuitBreaker::recordFailure($key);
            throw $e;
        }
    }

    /** @return list<array<string, mixed>> */
    private function rows(mixed $data): array
    {
        if (! is_array($data)) {
            throw new RuntimeException('Invalid Bing backlinks response.');
        }
        foreach (['d', 'Links', 'Details'] as $wrapper) {
            if (array_key_exists($wrapper, $data)) {
                return $this->rows($data[$wrapper]);
            }
        }
        if (isset($data['Url']) || isset($data['SourceUrl'])) {
            return [$data];
        }
        if (! array_is_list($data)) {
            throw new RuntimeException('Unknown Bing backlinks envelope.');
        }

        return array_values(array_filter($data, 'is_array'));
    }
}
