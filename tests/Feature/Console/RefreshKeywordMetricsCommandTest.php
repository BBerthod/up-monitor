<?php

namespace Tests\Feature\Console;

use App\Models\DataForSeoSpend;
use App\Models\Site;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RefreshKeywordMetricsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['services.dataforseo.login' => 'test-login', 'services.dataforseo.password' => 'test-password']);
        CircuitBreaker::reset('dataforseo');
        Http::preventStrayRequests();
    }

    /** Echo every requested keyword: volume = 100 × its length, difficulty = its length. */
    private function fakeProvider(bool $volumeFails = false): void
    {
        Http::fake(function (Request $request) use ($volumeFails) {
            $keywords = $request->data()[0]['keywords'];
            if (str_contains($request->url(), '/search_volume/live')) {
                return $volumeFails ? Http::response(['status_code' => 50000], 500) : Http::response(['status_code' => 20000, 'cost' => 0.075, 'tasks' => [[
                    'id' => 'sv', 'status_code' => 20000, 'result_count' => count($keywords),
                    'result' => array_map(fn (string $keyword) => ['keyword' => $keyword, 'search_volume' => $keyword === 'chaise ergonomique' ? null : 100 * mb_strlen($keyword)], $keywords),
                ]]]);
            }

            return Http::response(['status_code' => 20000, 'cost' => 0.0102, 'tasks' => [[
                'id' => 'kd', 'status_code' => 20000, 'result_count' => 1,
                'result' => [['items_count' => count($keywords), 'items' => array_map(fn (string $keyword) => ['keyword' => $keyword, 'keyword_difficulty' => mb_strlen($keyword)], $keywords)]],
            ]]]);
        });
    }

    public function test_groups_the_keywords_of_one_market_across_sites_in_one_task_per_endpoint(): void
    {
        $this->fakeProvider();
        $team = Team::factory()->create();
        $fr = ['market' => 'fr', 'location_code' => 2250, 'language_code' => 'fr'];
        $ergo = Site::factory()->for($team)->create();
        $other = Site::factory()->for($team)->create();
        $desk = TrackedKeyword::factory()->for($ergo)->create($fr + ['keyword' => 'bureau assis debout']);
        $chair = TrackedKeyword::factory()->for($other)->create($fr + ['keyword' => 'chaise ergonomique']);
        $symbol = TrackedKeyword::factory()->for($ergo)->create($fr + ['keyword' => 'bureau 120×60']);
        $us = TrackedKeyword::factory()->for($ergo)->create(['keyword' => 'standing desk']);
        TrackedKeyword::factory()->for($ergo)->create($fr + ['keyword' => 'inactive', 'active' => false]);

        $this->artisan('keywords:refresh-metrics')->assertSuccessful();

        Http::assertSentCount(4);
        $volumeFr = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->first(fn (Request $request) => str_ends_with($request->url(), '/v3/keywords_data/google_ads/search_volume/live') && $request->data()[0]['location_code'] === 2250);
        // Google Ads would refuse the whole task for the × sign: only the difficulty covers it.
        $this->assertSame([['location_code' => 2250, 'language_code' => 'fr', 'keywords' => ['bureau assis debout', 'chaise ergonomique']]], $volumeFr->data());
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v3/dataforseo_labs/google/bulk_keyword_difficulty/live')
            && $request->data()[0]['keywords'] === ['bureau assis debout', 'chaise ergonomique', 'bureau 120×60']);

        $this->assertSame([1900, 19], [$desk->fresh()->search_volume, $desk->fresh()->keyword_difficulty]);
        $this->assertSame([null, 18], [$chair->fresh()->search_volume, $chair->fresh()->keyword_difficulty]);
        $this->assertSame([null, 13], [$symbol->fresh()->search_volume, $symbol->fresh()->keyword_difficulty]);
        $this->assertSame(1300, $us->fresh()->search_volume);
        $this->assertTrue($desk->fresh()->metrics_checked_at->equalTo(now()));
        // Two sites in one task: the ledger row has no single site.
        $this->assertSame(4, DataForSeoSpend::count());
        $this->assertSame([null, $ergo->id], DataForSeoSpend::query()->where('endpoint', 'keywords_data/google_ads_search_volume')->orderBy('id')->pluck('site_id')->all());

        $this->artisan('keywords:refresh-metrics')->assertSuccessful();
        Http::assertSentCount(4);

        Sanctum::actingAs(User::factory()->create(['team_id' => $team->id]), ['seo:read']);
        $this->getJson("/api/sites/{$ergo->id}/tracked-keywords?market=fr&q=assis")->assertOk()
            ->assertJsonPath('data.0.search_volume', 1900)
            ->assertJsonPath('data.0.keyword_difficulty', 19)
            ->assertJsonPath('data.0.metrics_checked_at', now()->toIso8601String());
    }

    public function test_a_failed_volume_call_keeps_the_previous_volume_and_saves_the_difficulty(): void
    {
        $this->fakeProvider(volumeFails: true);
        $site = Site::factory()->for(Team::factory())->create();
        $keyword = TrackedKeyword::factory()->for($site)->create(['keyword' => 'standing desk', 'search_volume' => 700, 'metrics_checked_at' => now()->subMonths(2)]);

        $this->artisan('keywords:refresh-metrics', ['--site' => $site->id])->assertSuccessful();

        $keyword->refresh();
        $this->assertSame([700, 13], [$keyword->search_volume, $keyword->keyword_difficulty]);
        $this->assertTrue($keyword->metrics_checked_at->equalTo(now()));
        $this->assertTrue(DataForSeoSpend::query()->where('endpoint', 'keywords_data/google_ads_search_volume')->sole()->estimated);
    }

    public function test_dry_run_and_budget_send_nothing(): void
    {
        Http::fake();
        $site = Site::factory()->for(Team::factory())->create();
        TrackedKeyword::factory()->for($site)->count(3)->create();

        $this->artisan('keywords:refresh-metrics', ['--dry-run' => true])
            ->expectsOutputToContain('3 keywords, at most $0.0853')->assertSuccessful();
        config(['monitoring.dataforseo.research_budget_monthly_usd' => 0.05]);
        $this->artisan('keywords:refresh-metrics')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, TrackedKeyword::query()->whereNotNull('metrics_checked_at')->count());
    }
}
