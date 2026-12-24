<?php

namespace Tests\Feature\Console;

use App\Models\DataForSeoSpend;
use App\Models\LabsSnapshot;
use App\Models\Site;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LabsDiscoveryCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.dataforseo.login' => 'test-login', 'services.dataforseo.password' => 'test-password']);
        CircuitBreaker::reset('dataforseo');
        Http::preventStrayRequests();
    }

    private function fakeLabs(): void
    {
        Http::fake([
            '*/ranked_keywords/live' => Http::response(['status_code' => 20000, 'cost' => 0.0132, 'tasks' => [[
                'id' => 'rk-1', 'status_code' => 20000, 'cost' => 0.0132, 'result_count' => 1,
                'result' => [['total_count' => 812, 'items_count' => 2, 'items' => [
                    ['keyword_data' => ['keyword' => 'Bureau  Assis Debout', 'keyword_info' => ['search_volume' => 2400, 'cpc' => 0.83], 'keyword_properties' => ['keyword_difficulty' => 31]],
                        'ranked_serp_element' => ['serp_item' => ['type' => 'organic', 'rank_group' => 4, 'rank_absolute' => 6, 'url' => 'https://www.ergo.example/bureau', 'etv' => 120.5]]],
                    ['keyword_data' => ['keyword' => 'chaise ergonomique', 'keyword_info' => ['search_volume' => null]],
                        'ranked_serp_element' => ['serp_item' => ['type' => 'organic', 'rank_group' => 18, 'rank_absolute' => 21, 'url' => 'https://www.ergo.example/chaise', 'etv' => 3.1]]],
                ]]],
            ]]]),
            '*/competitors_domain/live' => Http::response(['status_code' => 20000, 'cost' => 0.0124, 'tasks' => [[
                'id' => 'cd-1', 'status_code' => 20000, 'cost' => 0.0124, 'result_count' => 1,
                'result' => [['total_count' => 90, 'items_count' => 2, 'items' => [
                    ['domain' => 'ergo.example', 'avg_position' => 9.1, 'intersections' => 812],
                    ['domain' => 'rival.test', 'avg_position' => 12.4, 'intersections' => 140, 'full_domain_metrics' => ['organic' => ['etv' => 5320.2, 'count' => 9100]]],
                ]]],
            ]]]),
        ]);
    }

    public function test_stores_both_snapshots_on_the_site_market_with_the_configured_limits(): void
    {
        $this->fakeLabs();
        $site = Site::factory()->for(Team::factory())->create(['primary_domain' => 'www.ergo.example', 'primary_locale' => 'fr']);

        $this->artisan('seo:labs-discovery')->assertSuccessful();

        $requests = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0]);
        $ranked = $requests->first(fn (Request $request) => str_ends_with($request->url(), '/v3/dataforseo_labs/google/ranked_keywords/live'))->data()[0];
        $this->assertSame(['target' => 'ergo.example', 'location_code' => 2250, 'language_code' => 'fr', 'limit' => 500,
            'item_types' => ['organic'], 'order_by' => ['ranked_serp_element.serp_item.etv,desc']], $ranked);
        $competitors = $requests->first(fn (Request $request) => str_ends_with($request->url(), '/v3/dataforseo_labs/google/competitors_domain/live'))->data()[0];
        $this->assertSame(['target' => 'ergo.example', 'location_code' => 2250, 'language_code' => 'fr', 'limit' => 50], $competitors);

        $snapshot = LabsSnapshot::query()->where('kind', LabsSnapshot::KIND_RANKED_KEYWORDS)->sole();
        $this->assertSame(['fr', 812, 2], [$snapshot->market, $snapshot->total_count, $snapshot->items_count]);
        $rows = $snapshot->rankedKeywords()->orderBy('id')->get();
        $this->assertSame('bureau assis debout', $rows[0]->keyword);
        $this->assertSame([2400, 31, 4, 6], [$rows[0]->search_volume, $rows[0]->keyword_difficulty, $rows[0]->position, $rows[0]->rank_absolute]);
        $this->assertNull($rows[1]->search_volume);

        // The target itself is not its own competitor.
        $competitor = LabsSnapshot::query()->where('kind', LabsSnapshot::KIND_COMPETITORS)->sole()->competitors()->sole();
        $this->assertSame(['rival.test', 140, 9100], [$competitor->domain, $competitor->intersections, $competitor->organic_count]);

        $this->assertSame(['labs/competitors_domain' => '0.012400', 'labs/ranked_keywords' => '0.013200'],
            DataForSeoSpend::query()->where('site_id', $site->id)->orderBy('endpoint')->pluck('cost_usd', 'endpoint')->all());
        $this->assertNotNull($snapshot->dataforseo_spend_id);
    }

    public function test_a_second_run_in_the_same_month_does_not_pay_again(): void
    {
        $this->fakeLabs();
        Site::factory()->for(Team::factory())->create(['primary_locale' => 'de']);

        $this->artisan('seo:labs-discovery')->assertSuccessful();
        $this->artisan('seo:labs-discovery')->assertSuccessful();
        Http::assertSentCount(2);

        $this->artisan('seo:labs-discovery', ['--force' => true, '--kind' => ['competitors']])->assertSuccessful();
        Http::assertSentCount(3);
    }

    public function test_market_falls_back_to_tracked_keywords_and_sites_without_market_are_skipped(): void
    {
        $this->fakeLabs();
        $team = Team::factory()->create();
        $withKeywords = Site::factory()->for($team)->create();
        TrackedKeyword::factory()->for($withKeywords)->count(2)->create(['market' => 'de', 'location_code' => 2276, 'language_code' => 'de']);
        TrackedKeyword::factory()->for($withKeywords)->create();
        $without = Site::factory()->for($team)->create();

        $this->artisan('seo:labs-discovery', ['--kind' => ['ranked_keywords']])->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->data()[0]['location_code'] === 2276);
        $this->assertFalse(LabsSnapshot::query()->where('site_id', $without->id)->exists());
    }

    public function test_only_the_requested_site_and_nothing_when_the_budget_is_spent(): void
    {
        $this->fakeLabs();
        $team = Team::factory()->create();
        $first = Site::factory()->for($team)->create(['primary_locale' => 'en']);
        Site::factory()->for($team)->create(['primary_locale' => 'en']);

        $this->artisan('seo:labs-discovery', ['--site' => $first->id])->assertSuccessful();
        $this->assertSame([$first->id], LabsSnapshot::query()->distinct()->pluck('site_id')->all());

        config(['monitoring.dataforseo.research_budget_monthly_usd' => 0.03]);
        $this->artisan('seo:labs-discovery')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_dry_run_and_inactive_sites_send_nothing(): void
    {
        Http::fake();
        Site::factory()->for(Team::factory())->create(['primary_locale' => 'fr']);
        Site::factory()->for(Team::factory())->create(['primary_locale' => 'fr', 'is_active' => false]);

        $this->artisan('seo:labs-discovery', ['--dry-run' => true])
            ->expectsOutputToContain('at most $0.0720')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, LabsSnapshot::count());
    }
}
