<?php

namespace App\Services\Seo;

use App\Models\Site;
use App\Services\KpiCollector;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class Ga4ReportClient
{
    private ?string $token = null;

    private int $tokenExpiresAt = 0;

    public function __construct(private readonly KpiCollector $kpiCollector) {}

    /** @return array{rows: list<array<string, mixed>>, metadata: array<string, mixed>}|null */
    public function report(Site $site, array $body, ?int $maxRows = null): ?array
    {
        if (empty($site->ga4_property)) {
            return null;
        }

        if ($this->token === null || now()->getTimestamp() >= $this->tokenExpiresAt) {
            $this->token = $this->kpiCollector->googleAccessTokenFor(['https://www.googleapis.com/auth/analytics.readonly']);
            $this->tokenExpiresAt = now()->getTimestamp() + 3000;
        }
        if ($this->token === null) {
            return null;
        }

        $property = preg_replace('/^p(?=\d)/', '', $site->ga4_property);
        $url = "https://analyticsdata.googleapis.com/v1beta/properties/{$property}:runReport";
        $rows = [];
        $metadata = [];
        $offset = 0;
        do {
            $limit = $maxRows === null ? 10000 : min(10000, $maxRows - $offset);
            $data = Http::timeout(30)->withToken($this->token)->post($url, $body + ['limit' => $limit, 'offset' => $offset])->throw()->json();
            if (! is_array($data) || (isset($data['rows']) && ! is_array($data['rows']))) {
                throw new RuntimeException('Invalid GA4 report.');
            }

            $page = $data['rows'] ?? [];
            array_push($rows, ...$page);
            if (is_array($data['metadata'] ?? null)) {
                $metadata = array_replace($metadata, $data['metadata']);
            }
            $offset += count($page);
        } while ($page !== [] && $offset < (int) ($data['rowCount'] ?? 0) && ($maxRows === null || $offset < $maxRows));

        return ['rows' => $maxRows === null ? $rows : array_slice($rows, 0, $maxRows), 'metadata' => $metadata];
    }
}
