<?php

namespace Tests\Feature\Services;

use App\Models\AiReferralDaily;
use App\Models\Site;
use App\Services\Seo\AiReferralCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiReferralCollectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    private function configureCredentials(): void
    {
        $resource = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($resource === false || ! @openssl_pkey_export($resource, $pem) || $pem === '') {
            $this->markTestSkipped('OpenSSL RSA key generation unavailable.');
        }
        config([
            'services.google.client_email' => 'test-sa@test-project.iam.gserviceaccount.com',
            'services.google.private_key' => $pem,
        ]);
    }

    private function row(string $day, string $source, array $metrics, ?string $path = null): array
    {
        $dimensions = [$day, $source];
        if ($path !== null) {
            $dimensions[] = $path;
        }

        return [
            'dimensionValues' => array_map(fn ($value) => ['value' => $value], $dimensions),
            'metricValues' => array_map(fn ($value) => ['value' => (string) $value], $metrics),
        ];
    }

    public function test_it_upserts_normalizes_and_keeps_the_top_ten_pages_per_source_and_day(): void
    {
        $this->configureCredentials();
        $site = Site::factory()->create(['ga4_property' => 'p123456789']);
        $from = now()->subDays(3)->startOfDay();
        $to = now()->subDay()->startOfDay();
        $pages = [];
        for ($i = 1; $i <= 12; $i++) {
            $pages[] = $this->row($to->format('Ymd'), 'CHATGPT.COM', [$i], '/page-'.$i);
        }
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]),
            'analyticsdata.googleapis.com/*' => Http::sequence()
                ->push(['rows' => [$this->row($to->format('Ymd'), 'CHATGPT.COM', [30, 20, 2])]])
                ->push(['rows' => $pages])
                ->push(['rows' => [$this->row($to->format('Ymd'), 'chatgpt.com', [35, 21, 3])]])
                ->push(['rows' => [$this->row($to->format('Ymd'), 'chatgpt.com', [35], '/revised')]]),
        ]);
        $collector = app(AiReferralCollector::class);
        $this->assertSame(1, $collector->collect($site, $from, $to));
        $daily = AiReferralDaily::sole();
        $this->assertSame('chatgpt.com', $daily->source);
        $this->assertSame($to->toDateString(), $daily->fresh()->day->toDateString());
        $this->assertSame(30, $daily->sessions);
        $this->assertCount(10, $daily->landing_pages);
        $this->assertSame(['path' => '/page-12', 'sessions' => 12], $daily->landing_pages[0]);
        $this->assertSame(1, $collector->collect($site, $from, $to));
        $this->assertSame(1, AiReferralDaily::count());
        $this->assertSame(35, $daily->fresh()->sessions);
        $this->assertSame(21, $daily->fresh()->engaged_sessions);
        $this->assertSame(3, $daily->fresh()->conversions);
        $this->assertSame([['path' => '/revised', 'sessions' => 35]], $daily->fresh()->landing_pages);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'properties/123456789:runReport')
            && $request['metrics'] === [['name' => 'sessions'], ['name' => 'engagedSessions'], ['name' => 'keyEvents']]
            && $request['dimensions'] === [['name' => 'date'], ['name' => 'sessionSource']]
            && $request['dimensionFilter']['filter']['inListFilter']['values'] === config('monitoring.ai_referrals.sources')
            && $request['dimensionFilter']['filter']['inListFilter']['caseSensitive'] === false
            && $request['dateRanges'][0]['startDate'] === $from->toDateString());
    }

    public function test_no_property_means_no_call_even_with_a_global_fallback(): void
    {
        Http::fake();
        config(['services.google.ga4_property_id' => '999']);
        $site = Site::factory()->create(['ga4_property' => null]);
        $this->assertSame(0, app(AiReferralCollector::class)->collect($site, now()->subDays(3), now()->subDay()));
        Http::assertNothingSent();
    }

    public function test_reports_are_paginated_and_a_revision_can_clear_a_previous_day(): void
    {
        $this->configureCredentials();
        $site = Site::factory()->create(['ga4_property' => '123']);
        $from = now()->subDays(3)->startOfDay();
        $to = now()->subDay()->startOfDay();
        $old = AiReferralDaily::factory()->for($site)->create(['day' => $from->toDateString()]);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]),
            'analyticsdata.googleapis.com/*' => Http::sequence()
                ->push(['rowCount' => 2, 'rows' => [$this->row($to->format('Ymd'), 'chatgpt.com', [4, 2, 0])]])
                ->push(['rowCount' => 2, 'rows' => [$this->row($to->format('Ymd'), 'claude.ai', [6, 3, 1])]])
                ->push(['rowCount' => 2, 'rows' => [$this->row($to->format('Ymd'), 'chatgpt.com', [4], '/chat')]])
                ->push(['rowCount' => 2, 'rows' => [$this->row($to->format('Ymd'), 'claude.ai', [6], '/claude')]]),
        ]);
        $this->assertSame(3, app(AiReferralCollector::class)->collect($site, $from, $to));
        $this->assertSame(0, $old->fresh()->sessions);
        $this->assertSame([], $old->fresh()->landing_pages);
        $this->assertDatabaseHas('ai_referral_daily', ['site_id' => $site->id, 'source' => 'claude.ai', 'sessions' => 6]);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), ':runReport') && $request['offset'] === 1);
    }

    public function test_a_failed_page_report_does_not_overwrite_stored_totals(): void
    {
        $this->configureCredentials();
        $site = Site::factory()->create(['ga4_property' => '123']);
        $old = AiReferralDaily::factory()->for($site)->create();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 3600]),
            'analyticsdata.googleapis.com/*' => Http::sequence()->push(['rows' => []])->push([], 503),
        ]);
        try {
            app(AiReferralCollector::class)->collect($site, now()->subDays(3), now()->subDay());
            $this->fail('Expected the failed report to throw.');
        } catch (\Illuminate\Http\Client\RequestException) {
            $this->assertSame(10, $old->fresh()->sessions);
        }
    }
}
