<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\DataForSeoSpend;
use App\Models\SerpQuery;
use App\Models\SerpResult;
use App\Models\SerpSnapshot;
use App\Models\Site;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Services\Serp\SerpOverlap;
use App\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SerpOverlapApiTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['services.dataforseo.login' => 'test-login', 'services.dataforseo.password' => 'test-password',
            'monitoring.dataforseo.research_budget_monthly_usd' => 3]);
        CircuitBreaker::reset('dataforseo');
        Http::preventStrayRequests();
        $this->team = Team::factory()->create();
        $this->user = User::factory()->create(['team_id' => $this->team->id]);
        Sanctum::actingAs($this->user, ['seo:write']);
    }

    public function test_tracked_snapshot_and_live_check_are_compared_and_the_live_check_is_paid_once(): void
    {
        $this->trackedSnapshot('standing desk', 'fr', now()->subDays(3), [
            1 => 'https://www.example.com/desks/?utm_source=x#top',
            2 => 'https://competitor.test/a',
            3 => 'https://shared.test/guide/',
        ]);
        $this->fakeLive([
            ['type' => 'organic', 'rank_group' => 1, 'rank_absolute' => 2, 'domain' => 'shared.test', 'url' => 'http://shared.test/guide', 'title' => 'Guide'],
            ['type' => 'people_also_ask', 'rank_group' => 1, 'rank_absolute' => 3],
            ['type' => 'organic', 'rank_group' => 2, 'rank_absolute' => 4, 'domain' => 'example.com', 'url' => 'https://example.com/desks', 'title' => 'Desks'],
            ['type' => 'organic', 'rank_group' => 11, 'rank_absolute' => 15, 'domain' => 'competitor.test', 'url' => 'https://competitor.test/a', 'title' => 'Beyond'],
        ]);
        $body = ['query_a' => 'Standing  Desk', 'query_b' => 'bureau assis debout', 'market' => 'fr'];

        $response = $this->postJson('/api/serp/overlap', $body)->assertOk()
            ->assertJsonPath('data.a.source', 'tracked')->assertJsonPath('data.a.query', 'standing desk')
            ->assertJsonPath('data.b.source', 'live')->assertJsonPath('data.b.tracked_keyword_id', null)
            ->assertJsonCount(3, 'data.a.results')->assertJsonCount(2, 'data.b.results')
            ->assertJsonPath('data.common', [
                ['url' => 'example.com/desks', 'rank_a' => 1, 'rank_b' => 2],
                ['url' => 'shared.test/guide', 'rank_a' => 3, 'rank_b' => 1],
            ])
            ->assertJsonPath('data.common_count', 2)->assertJsonPath('data.cost_usd', '0.002500');
        $this->assertSame(['rank' => 1, 'domain' => 'shared.test', 'url' => 'http://shared.test/guide', 'title' => 'Guide'], $response->json('data.b.results.0'));

        Http::assertSentCount(1);
        $sent = Http::recorded()[0][0];
        $this->assertStringEndsWith('/v3/serp/google/organic/live/advanced', $sent->url());
        $this->assertSame([[
            'keyword' => 'bureau assis debout', 'location_code' => 2250, 'language_code' => 'fr',
            'device' => 'desktop', 'depth' => 10, 'resolve_poisoned_results' => true,
        ]], $sent->data());
        $spend = DataForSeoSpend::sole();
        $this->assertSame([SerpOverlap::LIVE_ENDPOINT, $this->team->id, '0.002500'], [$spend->endpoint, $spend->team_id, $spend->cost_usd]);

        // Same comparison inside the window: both sides come from storage, nothing is paid.
        $this->postJson('/api/serp/overlap', $body)->assertOk()
            ->assertJsonPath('data.b.source', 'cache')->assertJsonPath('data.cost_usd', '0.000000')->assertJsonPath('data.common_count', 2);
        Http::assertSentCount(1);
        $this->assertSame(1, SerpQuery::count());
    }

    public function test_stale_snapshot_and_stale_check_are_checked_again_and_another_teams_data_is_ignored(): void
    {
        $this->trackedSnapshot('standing desk', 'fr', now()->subDays(31), [1 => 'https://example.com/']);
        $this->trackedSnapshot('standing desk', 'fr', now(), [1 => 'https://example.com/'], Team::factory()->create());
        $this->trackedSnapshot('standing desk', 'de', now(), [1 => 'https://example.com/']);
        SerpQuery::create(['team_id' => $this->team->id, 'market' => 'fr', 'keyword' => 'standing desk', 'location_code' => 2250,
            'language_code' => 'fr', 'results' => [], 'checked_at' => now()->subDays(31)]);
        $this->fakeLive([['type' => 'organic', 'rank_group' => 1, 'rank_absolute' => 1, 'domain' => 'example.com', 'url' => 'https://example.com/', 'title' => 'Us']]);

        $this->postJson('/api/serp/overlap', ['query_a' => 'standing desk', 'query_b' => 'standing desk', 'market' => 'fr'])->assertOk()
            ->assertJsonPath('data.a.source', 'live')->assertJsonPath('data.b.source', 'cache')
            ->assertJsonPath('data.common', [['url' => 'example.com', 'rank_a' => 1, 'rank_b' => 1]])
            ->assertJsonPath('data.cost_usd', '0.002500');
        Http::assertSentCount(1);
    }

    public function test_budget_refusal_and_provider_failure_are_reported_without_storing_a_result(): void
    {
        Http::fake(['*' => Http::response(['status_code' => 20000, 'cost' => 0, 'tasks' => [['id' => 't', 'status_code' => 40501, 'status_message' => 'Invalid Field', 'cost' => 0]]])]);
        config(['monitoring.dataforseo.research_budget_monthly_usd' => 0.001]);
        $body = ['query_a' => 'a', 'query_b' => 'b', 'market' => 'fr'];
        $this->postJson('/api/serp/overlap', $body)->assertStatus(429);
        Http::assertNothingSent();

        config(['monitoring.dataforseo.research_budget_monthly_usd' => 3]);
        $this->postJson('/api/serp/overlap', $body)->assertStatus(502);
        Http::assertSentCount(1);
        $this->assertSame(0, SerpQuery::count());
        $spend = DataForSeoSpend::sole();
        $this->assertSame([false, '0.000000'], [$spend->estimated, $spend->cost_usd], 'The refused task is in the ledger at the cost the API returned.');
    }

    public function test_validation_ability_and_configuration(): void
    {
        $this->postJson('/api/serp/overlap', ['query_a' => 'a', 'query_b' => ' ', 'market' => 'xx'])
            ->assertUnprocessable()->assertJsonValidationErrors(['query_b', 'market']);

        Sanctum::actingAs($this->user, ['seo:read']);
        $this->postJson('/api/serp/overlap', ['query_a' => 'a', 'query_b' => 'b', 'market' => 'fr'])->assertForbidden();

        Sanctum::actingAs($this->user, ['seo:write']);
        config(['services.dataforseo.login' => null]);
        $this->postJson('/api/serp/overlap', ['query_a' => 'a', 'query_b' => 'b', 'market' => 'fr'])->assertStatus(503);
    }

    /** @param  array<int, string>  $urls  Organic URLs by rank. */
    private function trackedSnapshot(string $keyword, string $market, \DateTimeInterface $checkedAt, array $urls, ?Team $team = null): void
    {
        $site = Site::factory()->for($team ?? $this->team)->create();
        $tracked = TrackedKeyword::factory()->for($site)->create(['keyword' => $keyword, 'market' => $market]);
        $snapshot = SerpSnapshot::factory()->for($tracked)->create(['checked_at' => $checkedAt]);
        foreach ($urls as $rank => $url) {
            SerpResult::factory()->for($snapshot, 'snapshot')->create([
                'type' => 'organic', 'rank_group' => $rank, 'rank_absolute' => $rank,
                'domain' => parse_url($url, PHP_URL_HOST), 'url' => $url, 'title' => "Result {$rank}",
            ]);
        }
        SerpResult::factory()->for($snapshot, 'snapshot')->create(['type' => 'people_also_ask', 'rank_group' => 1, 'rank_absolute' => 99, 'url' => null]);
    }

    /** @param  list<array<string, mixed>>  $items */
    private function fakeLive(array $items): void
    {
        Http::fake(fn (Request $request) => Http::response(['status_code' => 20000, 'cost' => 0.0025, 'tasks' => [[
            'id' => 'live-1', 'status_code' => 20000, 'cost' => 0.0025, 'data' => $request->data()[0],
            'result' => [['keyword' => $request->data()[0]['keyword'], 'datetime' => now()->format('Y-m-d H:i:s P'),
                'items_count' => count($items), 'items' => $items]],
        ]]]));
    }
}
