<?php

namespace Tests\Feature\Services;

use App\Exceptions\GooglePSI429Exception;
use App\Models\Monitor;
use App\Models\MonitorLighthouseScore;
use App\Models\Team;
use App\Services\LighthouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class LighthouseServiceTest extends TestCase
{
    use RefreshDatabase;

    private LighthouseService $service;

    /** @var array<mixed> */
    private array $fixtureData;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(LighthouseService::class);
        $this->fixtureData = json_decode(
            file_get_contents(base_path('tests/Fixtures/psi-response.json')),
            true
        );
    }

    protected function tearDown(): void
    {
        // Local dev containers resolve CACHE_STORE to the real shared Redis
        // (phpunit.xml's forced `array` override isn't honored there), so the
        // 403/429 tests below leave real key-disable/quota-exhausted flags
        // behind that leak into later tests run in the same file. Clear the
        // exact keys LighthouseService writes (see its quotaKey()/disabledKey()
        // helpers) so this suite stays order-independent.
        Cache::forget('psi:quota:0:'.now()->format('Y-m-d'));
        Cache::forget('psi:disabled:0');
        Cache::forget('psi:cooldown:0');

        parent::tearDown();
    }

    // ──────────────────────────────────────────────────
    // Happy path
    // ──────────────────────────────────────────────────

    public function test_parses_full_psi_response_and_creates_score_record(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['url' => 'https://example.com']);

        Http::fake([
            'googleapis.com*' => Http::response($this->fixtureData, 200),
        ]);

        $score = $this->service->audit($monitor);

        $this->assertInstanceOf(MonitorLighthouseScore::class, $score);
        $this->assertEquals(92, $score->performance);
        $this->assertEquals(87, $score->accessibility);
        $this->assertEquals(75, $score->best_practices);
        $this->assertEquals(98, $score->seo);

        // Numeric values rounded to 1 decimal (parseAudit precision=1 for these).
        $this->assertEquals(1234.5, $score->fcp);
        $this->assertEquals(2345.6, $score->lcp);
        $this->assertEquals(1500.0, $score->speed_index);
        $this->assertEquals(120.0, $score->tbt);
        // CLS rounded to 4 decimal places.
        $this->assertEquals(0.0512, $score->cls);

        $this->assertDatabaseHas('monitor_lighthouse_scores', [
            'monitor_id' => $monitor->id,
            'performance' => 92,
            'accessibility' => 87,
            'best_practices' => 75,
            'seo' => 98,
        ]);
    }

    public function test_scored_at_is_set_on_created_record(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['url' => 'https://example.com']);

        Http::fake([
            'googleapis.com*' => Http::response($this->fixtureData, 200),
        ]);

        $score = $this->service->audit($monitor);

        $this->assertNotNull($score->scored_at);
        $this->assertEqualsWithDelta(now()->timestamp, $score->scored_at->timestamp, 5);
    }

    public function test_persists_observed_lcp_and_benchmark_index_from_psi_response(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['url' => 'https://example.com']);

        $data = $this->fixtureData;
        data_set($data, 'lighthouseResult.audits.metrics.details.items.0.observedLargestContentfulPaint', 1623.44);
        data_set($data, 'lighthouseResult.environment.benchmarkIndex', 402.34);

        Http::fake([
            'googleapis.com*' => Http::response($data, 200),
        ]);

        $score = $this->service->audit($monitor);

        $this->assertEquals(1623.4, $score->lcp_observed);
        $this->assertEquals(402.3, $score->benchmark_index);

        $this->assertDatabaseHas('monitor_lighthouse_scores', [
            'monitor_id' => $monitor->id,
            'lcp_observed' => 1623.4,
            'benchmark_index' => 402.3,
        ]);
    }

    public function test_persists_lcp_element_from_lighthouse_13_breakdown_insight(): void
    {
        $monitor = Monitor::factory()->for(Team::factory())->create(['url' => 'https://example.com']);

        // Lighthouse 13 shape: the LCP node sits in lcp-breakdown-insight, next to
        // the subparts table.
        $data = $this->fixtureData;
        data_set($data, 'lighthouseResult.audits.lcp-breakdown-insight.details', [
            'type' => 'list',
            'items' => [
                ['type' => 'table', 'items' => [['subpart' => 'timeToFirstByte', 'duration' => 319.8]]],
                [
                    'type' => 'node',
                    'selector' => 'body > div.fc-consent-root > div.fc-dialog-container',
                    'nodeLabel' => 'This site asks for consent to use your data',
                ],
            ],
        ]);

        Http::fake(['googleapis.com*' => Http::response($data, 200)]);

        $score = $this->service->audit($monitor);

        $this->assertSame('body > div.fc-consent-root > div.fc-dialog-container', $score->lcp_element);
        $this->assertDatabaseHas('monitor_lighthouse_scores', [
            'monitor_id' => $monitor->id,
            'lcp_element' => 'body > div.fc-consent-root > div.fc-dialog-container',
        ]);
    }

    public function test_persists_lcp_element_from_legacy_lcp_element_audit(): void
    {
        $monitor = Monitor::factory()->for(Team::factory())->create(['url' => 'https://example.com']);

        // Lighthouse 12 and older: largest-contentful-paint-element, node nested in
        // a table item; no selector here, so the label is kept.
        $data = $this->fixtureData;
        data_set($data, 'lighthouseResult.audits.largest-contentful-paint-element.details', [
            'type' => 'list',
            'items' => [
                ['type' => 'table', 'items' => [['node' => ['type' => 'node', 'nodeLabel' => 'Hero image']]]],
            ],
        ]);

        Http::fake(['googleapis.com*' => Http::response($data, 200)]);

        $this->assertSame('Hero image', $this->service->audit($monitor)->lcp_element);
    }

    public function test_persists_the_layout_shift_elements_capped_at_five(): void
    {
        $monitor = Monitor::factory()->for(Team::factory())->create(['url' => 'https://example.com']);

        $items = [];
        foreach (range(1, 7) as $i) {
            $items[] = ['node' => ['type' => 'node', 'selector' => "div.slot-$i"], 'score' => 0.1 * $i];
        }
        // An item without node is skipped.
        array_unshift($items, ['score' => 0.9]);

        $data = $this->fixtureData;
        data_set($data, 'lighthouseResult.audits.layout-shifts.details', ['type' => 'table', 'items' => $items]);

        Http::fake(['googleapis.com*' => Http::response($data, 200)]);

        $score = $this->service->audit($monitor);

        $this->assertCount(5, $score->layout_shifts);
        $this->assertSame(['selector' => 'div.slot-1', 'score' => 0.1], $score->layout_shifts[0]);
    }

    public function test_layout_shifts_is_null_when_lighthouse_reports_none(): void
    {
        $monitor = Monitor::factory()->for(Team::factory())->create(['url' => 'https://example.com']);

        Http::fake(['googleapis.com*' => Http::response($this->fixtureData, 200)]);

        $this->assertNull($this->service->audit($monitor)->layout_shifts);
    }

    public function test_lcp_element_is_null_when_lighthouse_reports_none(): void
    {
        $monitor = Monitor::factory()->for(Team::factory())->create(['url' => 'https://example.com']);

        Http::fake(['googleapis.com*' => Http::response($this->fixtureData, 200)]);

        $this->assertNull($this->service->audit($monitor)->lcp_element);
    }

    public function test_missing_audit_metrics_stored_as_null(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['url' => 'https://example.com']);

        // Strip all audit entries from the response.
        $partial = $this->fixtureData;
        $partial['lighthouseResult']['audits'] = [];

        Http::fake([
            'googleapis.com*' => Http::response($partial, 200),
        ]);

        $score = $this->service->audit($monitor);

        $this->assertNull($score->lcp);
        $this->assertNull($score->fcp);
        $this->assertNull($score->cls);
        $this->assertNull($score->tbt);
        $this->assertNull($score->speed_index);
        $this->assertNull($score->lcp_observed);
        $this->assertNull($score->benchmark_index);
    }

    public function test_missing_category_score_stored_as_zero(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['url' => 'https://example.com']);

        $partial = $this->fixtureData;
        $partial['lighthouseResult']['categories'] = [];

        Http::fake([
            'googleapis.com*' => Http::response($partial, 200),
        ]);

        $score = $this->service->audit($monitor);

        $this->assertEquals(0, $score->performance);
        $this->assertEquals(0, $score->accessibility);
        $this->assertEquals(0, $score->best_practices);
        $this->assertEquals(0, $score->seo);
    }

    // ──────────────────────────────────────────────────
    // Error paths
    // ──────────────────────────────────────────────────

    public function test_handles_400_bad_request_throws_runtime_exception(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['url' => 'https://example.com/api/health/quick']);

        Http::fake([
            'googleapis.com*' => Http::response(['error' => 'invalid url'], 400),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/400/');

        $this->service->audit($monitor);
    }

    public function test_handles_429_quota_exceeded_throws_runtime_exception(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['url' => 'https://example.com']);

        Http::fake([
            'googleapis.com*' => Http::response(['error' => 'quota exceeded'], 429),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/429/');

        $this->service->audit($monitor);
    }

    public function test_429_puts_key_in_cooldown_without_touching_daily_counter(): void
    {
        $monitor = Monitor::factory()->for(Team::factory()->create())->create(['url' => 'https://example.com']);

        Http::fake(['googleapis.com*' => Http::response(['error' => 'rate limited'], 429)]);

        try {
            $this->service->audit($monitor);
            $this->fail('Expected GooglePSI429Exception');
        } catch (GooglePSI429Exception) {
            // expected
        }

        $this->assertTrue(Cache::has('psi:cooldown:0'));
        $this->assertNull(Cache::get('psi:quota:0:'.now()->format('Y-m-d')));
    }

    public function test_key_is_used_again_after_cooldown_expires(): void
    {
        $monitor = Monitor::factory()->for(Team::factory()->create())->create(['url' => 'https://example.com']);

        Http::fake(['googleapis.com*' => Http::sequence()
            ->push(['error' => 'rate limited'], 429)
            ->push($this->fixtureData, 200)]);

        try {
            $this->service->audit($monitor);
        } catch (GooglePSI429Exception) {
            // expected
        }

        $this->travel(16)->minutes();

        $score = $this->service->audit($monitor);

        $this->assertEquals(92, $score->performance);
    }

    public function test_all_keys_in_cooldown_throws_429_without_calling_psi(): void
    {
        $monitor = Monitor::factory()->for(Team::factory()->create())->create(['url' => 'https://example.com']);

        Cache::put('psi:cooldown:0', true, now()->addMinutes(10));
        Http::fake(['googleapis.com*' => Http::response($this->fixtureData, 200)]);

        try {
            $this->service->audit($monitor);
            $this->fail('Expected GooglePSI429Exception');
        } catch (GooglePSI429Exception) {
            Http::assertNothingSent();
        }
    }

    public function test_handles_403_invalid_key_throws_runtime_exception(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['url' => 'https://example.com']);

        Http::fake([
            'googleapis.com*' => Http::response(['error' => 'forbidden'], 403),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/403/');

        $this->service->audit($monitor);
    }

    public function test_handles_500_server_error_throws_runtime_exception(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['url' => 'https://example.com']);

        Http::fake([
            'googleapis.com*' => Http::response('Internal Server Error', 500),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/500/');

        $this->service->audit($monitor);
    }

    public function test_handles_missing_lighthouse_result_key_throws_runtime_exception(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create(['url' => 'https://example.com']);

        Http::fake([
            'googleapis.com*' => Http::response(['unexpectedKey' => 'data'], 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Invalid Lighthouse/i');

        $this->service->audit($monitor);
    }

    // ──────────────────────────────────────────────────
    // Field data (CrUX)
    // ──────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function fieldExperience(int $lcp, string $lcpCategory, int $cls, int $inp): array
    {
        return [
            'metrics' => [
                'LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => $lcp, 'category' => $lcpCategory],
                'CUMULATIVE_LAYOUT_SHIFT_SCORE' => ['percentile' => $cls, 'category' => 'FAST'],
                'INTERACTION_TO_NEXT_PAINT' => ['percentile' => $inp, 'category' => 'AVERAGE'],
            ],
        ];
    }

    private function monitorForField(): Monitor
    {
        return Monitor::factory()->for(Team::factory()->create())->create(['url' => 'https://example.com']);
    }

    public function test_persists_url_field_data_from_loading_experience(): void
    {
        $monitor = $this->monitorForField();

        $data = $this->fixtureData;
        $data['loadingExperience'] = $this->fieldExperience(900, 'FAST', 8, 250);
        $data['originLoadingExperience'] = $this->fieldExperience(4000, 'SLOW', 30, 600);

        Http::fake(['googleapis.com*' => Http::response($data, 200)]);

        $score = $this->service->audit($monitor)->fresh();

        $this->assertSame(900, $score->field_lcp_ms);
        $this->assertSame('FAST', $score->field_lcp_category);
        $this->assertEquals(0.08, $score->field_cls);
        $this->assertSame('FAST', $score->field_cls_category);
        $this->assertSame(250, $score->field_inp_ms);
        $this->assertSame('AVERAGE', $score->field_inp_category);
        $this->assertSame('url', $score->field_source);
    }

    public function test_falls_back_to_origin_loading_experience(): void
    {
        $monitor = $this->monitorForField();

        $data = $this->fixtureData;
        unset($data['loadingExperience']);
        $data['originLoadingExperience'] = $this->fieldExperience(4000, 'SLOW', 30, 600);

        Http::fake(['googleapis.com*' => Http::response($data, 200)]);

        $score = $this->service->audit($monitor)->fresh();

        $this->assertSame(4000, $score->field_lcp_ms);
        $this->assertSame('SLOW', $score->field_lcp_category);
        $this->assertSame('origin', $score->field_source);
    }

    public function test_field_data_is_null_without_loading_experience(): void
    {
        $monitor = $this->monitorForField();

        $data = $this->fixtureData;
        unset($data['loadingExperience'], $data['originLoadingExperience']);

        Http::fake(['googleapis.com*' => Http::response($data, 200)]);

        $score = $this->service->audit($monitor)->fresh();

        $this->assertNull($score->field_lcp_ms);
        $this->assertNull($score->field_lcp_category);
        $this->assertNull($score->field_cls);
        $this->assertNull($score->field_inp_ms);
        $this->assertNull($score->field_source);
    }

    public function test_empty_url_loading_experience_falls_back_to_origin(): void
    {
        $monitor = $this->monitorForField();

        $data = $this->fixtureData;
        $data['loadingExperience'] = ['id' => 'https://example.com/', 'initial_url' => 'https://example.com/'];
        $data['originLoadingExperience'] = $this->fieldExperience(1200, 'FAST', 5, 150);

        Http::fake(['googleapis.com*' => Http::response($data, 200)]);

        $score = $this->service->audit($monitor)->fresh();

        $this->assertSame('origin', $score->field_source);
        $this->assertSame(1200, $score->field_lcp_ms);
    }
}
