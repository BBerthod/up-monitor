<?php

namespace Tests\Feature\Services\Seo;

use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Models\UrlBacklinkSnapshot;
use App\Services\Seo\BingBacklinkCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BingBacklinkCollectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Cache::flush();
        config(['services.bing.api_key' => 'test-bing']);
    }

    public function test_paginated_counts_are_crossed_with_tracked_urls_and_d_samples_are_capped(): void
    {
        $site = Site::factory()->create(['bing_url' => 'https://www.bing.com/webmasters/?siteUrl=https%3A%2F%2Fexample.com']);
        foreach (['a', 'b', 'missing'] as $path) {
            TrackedKeyword::factory()->for($site)->create(['target_url' => 'https://example.com/'.$path]);
        }
        $links = array_map(fn (int $n): array => ['SourceUrl' => 'https://source.com/'.$n, 'AnchorText' => 'Anchor '.$n], range(1, 25));
        Http::fake(function ($request) use ($links) {
            if (str_contains($request->url(), 'GetUrlLinks')) {
                return Http::response(['d' => ['Details' => $links]]);
            }

            return Http::response(['d' => ['Links' => match ((int) ($request->data()['page'] ?? -1)) {
                0 => [['Url' => 'http://EXAMPLE.com/a#fragment', 'Count' => 42], ['Url' => 'https://example.com/untracked', 'Count' => 900]],
                1 => [['Url' => 'https://example.com/b', 'Count' => 7]],
                default => [],
            }]]);
        });

        $this->assertSame(3, app(BingBacklinkCollector::class)->collect($site));
        Http::assertSentCount(6);
        Http::assertSent(fn ($request) => ($request->data()['apikey'] ?? null) === 'test-bing' && ($request->data()['siteUrl'] ?? null) === 'https://example.com/');
        $snapshots = UrlBacklinkSnapshot::where('site_id', $site->id)->get()->keyBy('url');
        $this->assertSame(42, $snapshots['https://example.com/a']->link_count);
        $this->assertSame(7, $snapshots['https://example.com/b']->link_count);
        $this->assertSame(0, $snapshots['https://example.com/missing']->link_count);
        $this->assertCount(20, $snapshots['https://example.com/a']->sample);
        $this->assertSame(['source_url' => 'https://source.com/1', 'anchor_text' => 'Anchor 1'], $snapshots['https://example.com/a']->sample[0]);
        $this->assertTrue($snapshots['https://example.com/a']->fresh()->captured_at->equalTo(now()));
    }

    public function test_count_pagination_and_sample_requests_have_hard_caps(): void
    {
        $site = Site::factory()->create(['bing_url' => 'https://example.com/']);
        foreach (range(1, 51) as $n) {
            TrackedKeyword::factory()->for($site)->create(['target_url' => 'https://example.com/'.sprintf('%02d', $n)]);
        }
        Http::fake(function ($request) {
            return str_contains($request->url(), 'GetLinkCounts')
                ? Http::response(['d' => [['Url' => 'https://example.com/01', 'Count' => 10]]])
                : Http::response(['d' => []]);
        });

        $this->assertSame(51, app(BingBacklinkCollector::class)->collect($site));
        Http::assertSentCount(70);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'GetLinkCounts') && (int) ($request->data()['page'] ?? -1) >= 20);
        Http::assertNotSent(fn ($request) => ($request->data()['link'] ?? null) === 'https://example.com/51');
        $this->assertNull(UrlBacklinkSnapshot::where('url', 'https://example.com/51')->firstOrFail()->sample);
    }

    public function test_no_call_without_either_the_site_configuration_or_the_key(): void
    {
        $site = Site::factory()->create(['bing_url' => null]);
        TrackedKeyword::factory()->for($site)->create(['target_url' => 'https://example.com/page']);
        Http::fake();
        $collector = app(BingBacklinkCollector::class);
        $this->assertSame(0, $collector->collect($site));
        $site->update(['bing_url' => 'https://example.com/']);
        config(['services.bing.api_key' => null]);
        $this->assertSame(0, $collector->collect($site));
        Http::assertNothingSent();
    }
}
