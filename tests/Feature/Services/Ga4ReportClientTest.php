<?php

namespace Tests\Feature\Services;

use App\Models\Site;
use App\Services\KpiCollector;
use App\Services\Seo\Ga4ReportClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class Ga4ReportClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    public function test_reports_paginate_preserve_metadata_and_reuse_a_short_lived_token(): void
    {
        $this->mock(KpiCollector::class, function (MockInterface $mock): void {
            $mock->shouldReceive('googleAccessTokenFor')->once()->with(['https://www.googleapis.com/auth/analytics.readonly'])->andReturn('token');
        });
        Http::fake(['analyticsdata.googleapis.com/*' => Http::sequence()
            ->push(['rowCount' => 2, 'metadata' => ['currencyCode' => 'EUR'], 'rows' => [['metricValues' => [['value' => '1']]]]])
            ->push(['rowCount' => 2, 'metadata' => ['timeZone' => 'Europe/Paris'], 'rows' => [['metricValues' => [['value' => '2']]]]])
            ->push(['rows' => []]),
        ]);
        $site = Site::factory()->create(['ga4_property' => 'p123']);
        $client = app(Ga4ReportClient::class);
        $report = $client->report($site, ['metrics' => [['name' => 'sessions']]]);
        $this->assertCount(2, $report['rows']);
        $this->assertSame(['currencyCode' => 'EUR', 'timeZone' => 'Europe/Paris'], $report['metadata']);
        $this->assertSame([], $client->report($site, [])['rows']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://analyticsdata.googleapis.com/v1beta/properties/123:runReport'
            && $request->hasHeader('Authorization', 'Bearer token') && $request['offset'] === 1 && $request['limit'] === 10000);
    }

    public function test_missing_credentials_skip_the_report(): void
    {
        Http::fake();
        $this->mock(KpiCollector::class, function (MockInterface $mock): void {
            $mock->shouldReceive('googleAccessTokenFor')->once()->andReturnNull();
        });
        $site = Site::factory()->create(['ga4_property' => '123']);
        $this->assertNull(app(Ga4ReportClient::class)->report($site, []));
        Http::assertNothingSent();
    }

    public function test_invalid_report_rows_are_rejected(): void
    {
        $this->mock(KpiCollector::class, function (MockInterface $mock): void {
            $mock->shouldReceive('googleAccessTokenFor')->once()->andReturn('token');
        });
        Http::fake(['analyticsdata.googleapis.com/*' => Http::response(['rows' => 'invalid'])]);
        $site = Site::factory()->create(['ga4_property' => '123']);
        $this->expectException(RuntimeException::class);
        app(Ga4ReportClient::class)->report($site, []);
    }
}
