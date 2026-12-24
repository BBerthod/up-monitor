<?php

namespace App\Services\Seo;

use App\Models\Site;
use App\Models\UrlCruxSnapshot;
use App\Services\CruxCollector;
use App\Support\CircuitBreaker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class UrlCruxCollector
{
    public function __construct(private readonly TrackedPages $pages, private readonly CruxCollector $crux) {}

    public function collect(Site $site): int
    {
        $apiKey = $this->crux->apiKey();
        $key = 'url-crux:'.$site->id;
        if ($apiKey === null || CircuitBreaker::isOpen($key)) {
            return 0;
        }

        $recent = UrlCruxSnapshot::query()->where('site_id', $site->id)->where('form_factor', 'PHONE')
            ->where('captured_at', '>', now()->subDays(7))->pluck('url_hash')->flip();
        $written = 0;
        foreach ($this->pages->forSite($site, 'daily') as $url) {
            $hash = hash('sha256', $url);
            if ($recent->has($hash)) {
                continue;
            }

            try {
                $response = Http::timeout(30)->post('https://chromeuxreport.googleapis.com/v1/records:queryRecord?key='.urlencode($apiKey), [
                    'url' => $url, 'formFactor' => 'PHONE',
                ]);
                $hasData = $response->status() !== 404;
                if ($hasData) {
                    $response->throw();
                    if (! is_array($response->json('record.metrics'))) {
                        throw new RuntimeException('Missing URL CrUX record.');
                    }
                }
                CircuitBreaker::recordSuccess($key);
            } catch (Throwable $e) {
                CircuitBreaker::recordFailure($key);
                throw $e;
            }

            $metrics = $hasData ? $response->json('record.metrics') : [];
            $end = $hasData ? $response->json('record.collectionPeriod.lastDate') : null;
            UrlCruxSnapshot::create([
                'site_id' => $site->id, 'url' => $url, 'url_hash' => $hash,
                'form_factor' => 'PHONE', 'has_data' => $hasData,
                'lcp_ms' => $this->crux->percentile($metrics, 'largest_contentful_paint'),
                'inp_ms' => $this->crux->percentile($metrics, 'interaction_to_next_paint'),
                'cls' => $this->crux->percentile($metrics, 'cumulative_layout_shift'),
                'fcp_ms' => $this->crux->percentile($metrics, 'first_contentful_paint'),
                'ttfb_ms' => $this->crux->percentile($metrics, 'experimental_time_to_first_byte'),
                'collection_period_end' => is_array($end) && isset($end['year'], $end['month'], $end['day'])
                    ? CarbonImmutable::create($end['year'], $end['month'], $end['day'])->toDateString() : null,
                'captured_at' => now(),
            ]);
            $written++;
        }

        return $written;
    }
}
