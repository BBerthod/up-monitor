<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\DataForSeoSpend;
use App\Models\KeywordResearch;
use App\Models\KeywordResearchRow;
use App\Models\Site;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Services\Keywords\KeywordResearchService;
use App\Services\Keywords\ResearchQuery;
use App\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class KeywordResearchApiTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['services.dataforseo.login' => 'test-login', 'services.dataforseo.password' => 'test-password',
            'monitoring.dataforseo.research_budget_monthly_usd' => 15,
            'monitoring.dataforseo.labs.cost_per_task_usd' => 0.012, 'monitoring.dataforseo.labs.cost_per_row_usd' => 0.00012]);
        CircuitBreaker::reset('dataforseo');
        Http::preventStrayRequests();
        $this->team = Team::factory()->create();
        $this->user = User::factory()->create(['team_id' => $this->team->id]);
        Sanctum::actingAs($this->user, ['seo:write', 'seo:read']);
    }

    public function test_seed_research_calls_keyword_ideas_once_and_the_same_research_is_then_served_from_storage(): void
    {
        $site = Site::factory()->for($this->team)->create();
        $tracked = TrackedKeyword::factory()->for($site)->create(['keyword' => 'standing desk', 'market' => 'fr']);
        $this->fakeLabs([
            $this->item('Standing Desk', 1900, 54, 2.4, 0.81, 'commercial'),
            $this->item('bureau ergonomique', 880, null, null, null, null, monthly: false),
            $this->item('desk lamp', 50, 12, 0.3, 0.2, 'transactional'),
            $this->item('chaise', 10, 1, 0.1, 0.1, 'informational'),
        ], 0.01248);
        $body = ['seed_keywords' => ['Standing  desk', 'bureau', 'standing desk'], 'market' => 'fr', 'limit' => 4,
            'min_volume' => 10, 'max_difficulty' => 60, 'intent' => 'commercial'];

        $response = $this->postJson('/api/keywords/research', $body)->assertOk()
            ->assertJsonPath('data.source', 'live')->assertJsonPath('data.mode', 'seeds')
            ->assertJsonPath('data.seed_keywords', ['bureau', 'standing desk'])->assertJsonPath('data.match', 'phrase')
            ->assertJsonPath('data.partial', false)->assertJsonPath('data.failed_seeds', [])
            ->assertJsonPath('data.filters', ['min_volume' => 10, 'max_difficulty' => 60, 'intent' => 'commercial'])
            ->assertJsonPath('data.cost_usd', '0.012480')
            ->assertJsonPath('data.budget.budget_usd', '15.000000')->assertJsonPath('data.budget.spent_usd', '0.012480')
            ->assertJsonPath('data.budget.remaining_usd', '14.987520')
            ->assertJsonCount(4, 'data.keywords');
        $this->assertSame([
            'keyword' => 'standing desk', 'seed' => 'standing desk', 'search_volume' => 1900, 'keyword_difficulty' => 54,
            'cpc' => 2.4, 'competition' => 0.81, 'intent' => 'commercial',
            'monthly_searches' => [['year' => 2026, 'month' => 11, 'search_volume' => 2000], ['year' => 2026, 'month' => 10, 'search_volume' => 1800]],
            'tracked_keyword_id' => $tracked->id,
        ], $response->json('data.keywords.0'));
        $this->assertSame(['bureau ergonomique', 'bureau', null, null, null, null, null, null],
            array_values(array_intersect_key($response->json('data.keywords.1'), array_flip(['keyword', 'seed', 'keyword_difficulty', 'cpc', 'competition', 'intent', 'monthly_searches', 'tracked_keyword_id']))));
        $this->assertSame('standing desk', $response->json('data.keywords.2.seed'), 'Seed sharing the most words.');
        $this->assertNull($response->json('data.keywords.3.seed'), 'No seed word in common.');

        Http::assertSentCount(1);
        $sent = Http::recorded()[0][0];
        $this->assertStringEndsWith('/v3/dataforseo_labs/google/keyword_ideas/live', $sent->url());
        $this->assertSame([[
            'location_code' => 2250, 'language_code' => 'fr', 'limit' => 4,
            'filters' => [['keyword_info.search_volume', '>=', 10], 'and', ['keyword_properties.keyword_difficulty', '<=', 60], 'and', ['search_intent_info.main_intent', '=', 'commercial']],
            'keywords' => ['bureau', 'standing desk'], 'closely_variants' => true,
        ]], $sent->data());
        $spend = DataForSeoSpend::sole();
        $this->assertSame([KeywordResearchService::ENDPOINT_IDEAS, null, '0.012480', 4, false], [$spend->endpoint, $spend->site_id, $spend->cost_usd, $spend->row_count, $spend->estimated]);

        // Same research, seeds in another order and case: served from storage, nothing paid.
        $body['seed_keywords'] = ['BUREAU', 'standing desk'];
        $this->postJson('/api/keywords/research', $body)->assertOk()
            ->assertJsonPath('data.source', 'cache')->assertJsonPath('data.research_id', $response->json('data.research_id'))
            ->assertJsonPath('data.cost_usd', '0.000000')->assertJsonCount(4, 'data.keywords');
        Http::assertSentCount(1);
        $this->assertSame(1, KeywordResearch::count());

        // Another limit is another research.
        $this->postJson('/api/keywords/research', [...$body, 'limit' => 5])->assertOk()->assertJsonPath('data.source', 'live');
        Http::assertSentCount(2);
    }

    public function test_broad_match_calls_keyword_ideas_without_closely_variants(): void
    {
        $this->fakeLabs([$this->item('jours fériés 2026', 90500, 10, 0.1, 0.1, 'informational')], 0.01212);

        $this->postJson('/api/keywords/research', ['seed_keywords' => ['volume de terreau'], 'market' => 'fr', 'match' => 'broad'])->assertOk()
            ->assertJsonPath('data.match', 'broad')->assertJsonPath('data.filters', null)
            ->assertJsonPath('data.keywords.0.seed', null);

        $sent = Http::recorded()[0][0];
        $this->assertStringEndsWith('/v3/dataforseo_labs/google/keyword_ideas/live', $sent->url());
        $this->assertSame([['location_code' => 2250, 'language_code' => 'fr', 'limit' => 100, 'keywords' => ['volume de terreau']]], $sent->data());
    }

    public function test_contains_match_calls_keyword_suggestions_once_per_seed_and_attributes_each_keyword_to_its_seed(): void
    {
        $bySeed = [
            'calendrier des semis' => [$this->item('calendrier des semis potager', 2400, 5, 0.2, 0.1, 'informational'), $this->item('semis calendrier lunaire', 880, 3, 0.1, 0.1, 'informational')],
            'espacement des plants' => [$this->item('espacement des plants de tomates', 1300, 2, 0.1, 0.1, 'informational'), $this->item('calendrier des semis potager', 2400, 5, 0.2, 0.1, 'informational')],
            'volume de terreau' => [$this->item('calcul volume de terreau', 590, 1, 0.3, 0.2, 'informational')],
        ];
        Http::fake(fn (Request $request) => Http::response(['status_code' => 20000, 'cost' => 0.0125, 'tasks' => [[
            'id' => 'labs-'.$request->data()[0]['keyword'], 'status_code' => 20000, 'status_message' => 'Ok.', 'cost' => 0.0125,
            'result' => [['total_count' => 10, 'items_count' => count($bySeed[$request->data()[0]['keyword']]), 'items' => $bySeed[$request->data()[0]['keyword']]]],
        ]]]));
        $body = ['seed_keywords' => ['volume de terreau', 'calendrier des semis', 'espacement des plants'], 'market' => 'fr', 'limit' => 4, 'match' => 'contains'];

        $response = $this->postJson('/api/keywords/research', $body)->assertOk()
            ->assertJsonPath('data.match', 'contains')->assertJsonPath('data.limit', 4)
            ->assertJsonPath('data.total_count', 30)->assertJsonPath('data.items_count', 4)
            ->assertJsonPath('data.cost_usd', '0.037500');
        $this->assertSame([
            ['calendrier des semis potager', 'calendrier des semis'],
            ['espacement des plants de tomates', 'espacement des plants'],
            ['semis calendrier lunaire', 'calendrier des semis'],
            ['calcul volume de terreau', 'volume de terreau'],
        ], array_map(fn (array $row): array => [$row['keyword'], $row['seed']], $response->json('data.keywords')));

        Http::assertSentCount(3);
        $sent = array_map(fn (array $pair): array => [$pair[0]->url(), $pair[0]->data()], Http::recorded()->all());
        foreach (['calendrier des semis', 'espacement des plants', 'volume de terreau'] as $i => $seed) {
            $this->assertStringEndsWith('/v3/dataforseo_labs/google/keyword_suggestions/live', $sent[$i][0]);
            // The limit of 4 shared between three seeds: 2 keywords asked of each.
            $this->assertSame([['keyword' => $seed, 'location_code' => 2250, 'language_code' => 'fr', 'limit' => 2]], $sent[$i][1]);
        }
        $spend = DataForSeoSpend::sole();
        $this->assertSame([KeywordResearchService::ENDPOINT_SUGGESTIONS, 3, 5, '0.037500'], [$spend->endpoint, $spend->tasks, $spend->row_count, $spend->cost_usd]);

        // Same seeds in phrase match are another research.
        $this->assertNull(app(KeywordResearchService::class)->cached($this->team->id, ResearchQuery::fromSeeds($body['seed_keywords'], 'fr', 4, [], 'phrase')));
        $this->assertNotNull(app(KeywordResearchService::class)->cached($this->team->id, ResearchQuery::fromSeeds($body['seed_keywords'], 'fr', 4, [], 'contains')));
    }

    public function test_a_failed_seed_call_keeps_the_other_seeds_as_a_partial_research_served_again_for_free(): void
    {
        Http::fake(fn (Request $request) => Http::response(['status_code' => 20000, 'cost' => 0.0125, 'tasks' => [
            $request->data()[0]['keyword'] === 'espacement des plants'
                ? ['id' => 'failed', 'status_code' => 40501, 'status_message' => 'Invalid Field: keyword.', 'cost' => 0.0125, 'result' => null]
                : ['id' => 'ok', 'status_code' => 20000, 'status_message' => 'Ok.', 'cost' => 0.0125,
                    'result' => [['total_count' => 7, 'items_count' => 1, 'items' => [$this->item($request->data()[0]['keyword'].' facile', 100, 1, 0.1, 0.1, 'informational')]]]],
        ]]));
        $body = ['seed_keywords' => ['calendrier des semis', 'espacement des plants', 'volume de terreau'], 'market' => 'fr', 'match' => 'contains'];

        $response = $this->postJson('/api/keywords/research', $body)->assertOk()
            ->assertJsonPath('data.source', 'live')->assertJsonPath('data.partial', true)
            ->assertJsonPath('data.failed_seeds', [['seed' => 'espacement des plants', 'status_code' => 40501, 'status_message' => 'Invalid Field: keyword.']])
            ->assertJsonPath('data.filters', null)->assertJsonPath('data.total_count', 14)
            ->assertJsonPath('data.cost_usd', '0.037500');
        $this->assertEqualsCanonicalizing([['calendrier des semis facile', 'calendrier des semis'], ['volume de terreau facile', 'volume de terreau']],
            array_map(fn (array $row): array => [$row['keyword'], $row['seed']], $response->json('data.keywords')));
        Http::assertSentCount(3);

        // The three paid calls are not paid again: the same research is served from storage.
        $this->postJson('/api/keywords/research', $body)->assertOk()
            ->assertJsonPath('data.source', 'cache')->assertJsonPath('data.research_id', $response->json('data.research_id'))
            ->assertJsonPath('data.partial', true)->assertJsonPath('data.failed_seeds.0.seed', 'espacement des plants');
        $this->getJson('/api/keywords/research/'.$response->json('data.research_id'))->assertOk()->assertJsonPath('data.partial', true);
        Http::assertSentCount(3);
        $this->assertSame(1, KeywordResearch::count());
    }

    public function test_every_seed_call_failing_stores_no_research_but_keeps_the_cost(): void
    {
        Http::fake(fn () => Http::response(['status_code' => 20000, 'cost' => 0.0, 'tasks' => [
            ['id' => 'failed', 'status_code' => 40501, 'status_message' => 'Invalid Field.', 'cost' => 0.0, 'result' => null],
        ]]));

        $this->postJson('/api/keywords/research', ['seed_keywords' => ['calendrier', 'terreau'], 'market' => 'fr', 'match' => 'contains'])->assertStatus(502);

        $this->assertSame(0, KeywordResearch::count());
        $this->assertSame([2, false], [DataForSeoSpend::sole()->tasks, DataForSeoSpend::sole()->estimated]);
    }

    public function test_include_words_are_sent_as_keyword_like_filters_before_the_limit(): void
    {
        $this->fakeLabs([], 0.012);

        $this->postJson('/api/keywords/research', ['seed_keywords' => ['calendrier des semis'], 'market' => 'fr', 'limit' => 50,
            'min_volume' => 10, 'include' => ['Terreau', ' semis ', 'plants', 'semis']])->assertOk()
            ->assertJsonPath('data.filters', ['min_volume' => 10, 'include' => ['plants', 'semis', 'terreau']]);
        $this->postJson('/api/keywords/research', ['target_domain' => 'garden-site-a.fr', 'market' => 'fr', 'include' => ['potager']])->assertOk()
            ->assertJsonPath('data.filters', ['include' => ['potager']]);
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['volume de terreau'], 'market' => 'fr', 'match' => 'contains',
            'include' => ['sac', 'litre']])->assertOk();

        $sent = array_map(fn (array $pair): array => $pair[0]->data()[0], Http::recorded()->all());
        $this->assertSame([
            ['keyword_info.search_volume', '>=', 10], 'and',
            [['keyword', 'like', '%plants%'], 'or', ['keyword', 'like', '%semis%'], 'or', ['keyword', 'like', '%terreau%']],
        ], $sent[0]['filters']);
        $this->assertSame(50, $sent[0]['limit']);
        $this->assertSame(['keyword', 'like', '%potager%'], $sent[1]['filters'], 'One word alone is one condition.');
        $this->assertSame([['keyword', 'like', '%litre%'], 'or', ['keyword', 'like', '%sac%']], $sent[2]['filters']);
        $this->assertSame('volume de terreau', $sent[2]['keyword']);

        // The include words are part of the research identity, in any order or case.
        $with = ResearchQuery::fromSeeds(['desk'], 'fr', 100, ['include' => ['Lamp', 'chair']]);
        $this->assertSame(KeywordResearchService::cacheKey($with), KeywordResearchService::cacheKey(ResearchQuery::fromSeeds(['desk'], 'fr', 100, ['include' => ['chair', 'lamp', 'lamp']])));
        $this->assertNotSame(KeywordResearchService::cacheKey($with), KeywordResearchService::cacheKey(ResearchQuery::fromSeeds(['desk'], 'fr', 100, [])));
        $this->assertSame(KeywordResearchService::cacheKey(ResearchQuery::fromSeeds(['desk'], 'fr', 100, [])),
            KeywordResearchService::cacheKey(ResearchQuery::fromSeeds(['desk'], 'fr', 100, ['include' => [' ']])), 'Blank include words are no filter.');
    }

    public function test_match_enters_the_cache_key(): void
    {
        $keys = array_map(fn (string $match): string => KeywordResearchService::cacheKey(ResearchQuery::fromSeeds(['desk'], 'fr', 100, [], $match)), ResearchQuery::MATCHES);

        $this->assertCount(3, array_unique($keys));
        $this->assertSame($keys[1], KeywordResearchService::cacheKey(ResearchQuery::fromSeeds(['Desk '], 'fr', 100, [])), 'phrase is the default.');
    }

    public function test_domain_research_calls_keywords_for_site_and_writes_the_site_in_the_ledger(): void
    {
        $site = Site::factory()->for($this->team)->create();
        $this->fakeLabs([$this->item('wood desk', 320, 20, 1.1, 0.4, 'commercial')], 0.01212);

        $this->postJson('/api/keywords/research', ['target_domain' => 'https://www.Example.com/shop?x=1', 'market' => 'en-CA', 'site_id' => $site->id])
            ->assertOk()->assertJsonPath('data.mode', 'domain')->assertJsonPath('data.target_domain', 'example.com')
            ->assertJsonPath('data.site_id', $site->id)->assertJsonPath('data.limit', 100)
            ->assertJsonPath('data.match', null)->assertJsonPath('data.keywords.0.seed', 'example.com')->assertJsonPath('data.keywords.0.keyword', 'wood desk');

        $sent = Http::recorded()[0][0];
        $this->assertStringEndsWith('/v3/dataforseo_labs/google/keywords_for_site/live', $sent->url());
        $this->assertSame([['location_code' => 2124, 'language_code' => 'en', 'limit' => 100, 'target' => 'example.com']], $sent->data());
        $spend = DataForSeoSpend::sole();
        $this->assertSame([KeywordResearchService::ENDPOINT_SITE, $site->id, $this->team->id], [$spend->endpoint, $spend->site_id, $spend->team_id]);
        $this->assertSame($spend->id, KeywordResearch::sole()->dataforseo_spend_id);
    }

    public function test_dry_run_sends_nothing_and_reports_the_estimate_and_the_budget(): void
    {
        DataForSeoSpend::create(['team_id' => $this->team->id, 'endpoint' => 'labs/ranked_keywords', 'tasks' => 1, 'row_count' => 1,
            'cost_usd' => 2.5, 'estimated' => false, 'spent_at' => now()]);
        Http::fake();

        $this->postJson('/api/keywords/research', ['seed_keywords' => ['desk'], 'market' => 'fr', 'dry_run' => true])->assertOk()
            ->assertJsonPath('data.dry_run', true)->assertJsonPath('data.cached_research_id', null)
            ->assertJsonPath('data.estimate_usd', '0.024000')->assertJsonPath('data.fits_budget', true)
            ->assertJsonPath('data.budget', ['budget_usd' => '15.000000', 'spent_usd' => '2.500000', 'remaining_usd' => '12.500000']);
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['desk'], 'market' => 'fr', 'limit' => 1000, 'dry_run' => true])->assertOk()
            ->assertJsonPath('data.estimate_usd', '0.132000');
        // One task per seed in contains: 3 × ($0.012 + 34 × $0.00012) for the limit of 100 shared by three seeds.
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['calendrier des semis', 'espacement des plants', 'volume de terreau'],
            'market' => 'fr', 'match' => 'contains', 'dry_run' => true])->assertOk()
            ->assertJsonPath('data.estimate_usd', '0.048240');
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['calendrier des semis', 'espacement des plants', 'volume de terreau'],
            'market' => 'fr', 'match' => 'phrase', 'dry_run' => true])->assertOk()
            ->assertJsonPath('data.estimate_usd', '0.024000');

        Http::assertNothingSent();
        $this->assertSame(0, KeywordResearch::count());
        $this->assertSame(1, DataForSeoSpend::count());
    }

    public function test_budget_refusal_returns_429_with_the_remaining_amount_and_sends_nothing(): void
    {
        config(['monitoring.dataforseo.research_budget_monthly_usd' => 0.02]);
        Http::fake();

        $this->postJson('/api/keywords/research', ['seed_keywords' => ['desk'], 'market' => 'de'])->assertStatus(429)
            ->assertJsonPath('estimate_usd', '0.024000')
            ->assertJsonPath('budget', ['budget_usd' => '0.020000', 'spent_usd' => '0.000000', 'remaining_usd' => '0.020000']);

        Http::assertNothingSent();
        $this->assertSame(0, DataForSeoSpend::count());
    }

    public function test_provider_failure_returns_502_and_a_lost_reply_is_logged_at_its_estimate(): void
    {
        Http::fake(['*' => Http::response([], 500)]);

        $this->postJson('/api/keywords/research', ['seed_keywords' => ['desk'], 'market' => 'es'])->assertStatus(502);

        $spend = DataForSeoSpend::sole();
        $this->assertSame([true, '0.024000'], [$spend->estimated, $spend->cost_usd]);
        $this->assertSame(0, KeywordResearch::count());
    }

    public function test_same_research_in_flight_returns_409(): void
    {
        config(['monitoring.dataforseo.keyword_research.lock_wait_seconds' => 0]);
        Http::fake();
        $query = ResearchQuery::fromSeeds(['desk'], 'it', 100, []);
        $lock = Cache::lock('keyword-research:'.$this->team->id.':'.KeywordResearchService::cacheKey($query), 60);
        $this->assertTrue($lock->get());

        $this->postJson('/api/keywords/research', ['seed_keywords' => ['desk'], 'market' => 'it'])->assertStatus(409);
        Http::assertNothingSent();
        $lock->release();
    }

    public function test_validation_ability_and_configuration(): void
    {
        $other = Site::factory()->create();
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['a'], 'target_domain' => 'example.com', 'market' => 'xx',
            'limit' => 1001, 'intent' => 'other', 'max_difficulty' => 101, 'site_id' => $other->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['seed_keywords', 'market', 'limit', 'intent', 'max_difficulty', 'site_id']);
        $this->postJson('/api/keywords/research', ['market' => 'fr'])
            ->assertUnprocessable()->assertJsonValidationErrors(['seed_keywords', 'target_domain']);
        $this->postJson('/api/keywords/research', ['seed_keywords' => array_fill(0, 21, 'a'), 'market' => 'fr'])
            ->assertUnprocessable()->assertJsonValidationErrors(['seed_keywords']);
        $this->postJson('/api/keywords/research', ['target_domain' => 'not a domain', 'market' => 'fr'])
            ->assertUnprocessable()->assertJsonValidationErrors(['target_domain']);
        Sanctum::actingAs($this->user, ['seo:read']);
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['a'], 'market' => 'fr'])->assertForbidden();

        Sanctum::actingAs($this->user, ['seo:write']);
        config(['services.dataforseo.login' => null]);
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['a'], 'market' => 'fr'])->assertStatus(503);
    }

    public function test_match_and_include_are_validated(): void
    {
        $this->postJson('/api/keywords/research', ['target_domain' => 'example.com', 'market' => 'fr', 'match' => 'phrase'])
            ->assertUnprocessable()->assertJsonValidationErrors(['match']);
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['desk'], 'market' => 'fr', 'match' => 'exact'])
            ->assertUnprocessable()->assertJsonValidationErrors(['match']);
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['ab', 'desk'], 'market' => 'fr', 'match' => 'contains'])
            ->assertUnprocessable()->assertJsonValidationErrors(['seed_keywords.0']);
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['one', 'two', 'three', 'four', 'five', 'six'], 'market' => 'fr', 'match' => 'contains'])
            ->assertUnprocessable()->assertJsonValidationErrors(['seed_keywords']);
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['one', 'two', 'three', 'four', 'five', 'six'], 'market' => 'fr', 'match' => 'phrase', 'dry_run' => true])
            ->assertOk();
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['desk'], 'market' => 'fr', 'include' => ['a', 'b', 'c', 'd', 'e', 'f']])
            ->assertUnprocessable()->assertJsonValidationErrors(['include']);
        $this->postJson('/api/keywords/research', ['seed_keywords' => ['desk'], 'market' => 'fr', 'include' => ['50%', 'a_b', 'a\\b', ' ']])
            ->assertUnprocessable()->assertJsonValidationErrors(['include.0', 'include.1', 'include.2', 'include.3']);
    }

    public function test_every_requested_market_is_researched_in_its_language(): void
    {
        $this->fakeLabs([], 0.012);
        $expected = ['fr' => [2250, 'fr'], 'de' => [2276, 'de'], 'es' => [2724, 'es'], 'it' => [2380, 'it'],
            'en' => [2840, 'en'], 'en-GB' => [2826, 'en'], 'en-CA' => [2124, 'en']];
        foreach (array_keys($expected) as $market) {
            $this->postJson('/api/keywords/research', ['seed_keywords' => ['desk'], 'market' => $market])->assertOk()
                ->assertJsonPath('data.keywords', [])->assertJsonPath('data.items_count', 0);
        }

        $sent = array_map(fn (array $pair): array => [$pair[0]->data()[0]['location_code'], $pair[0]->data()[0]['language_code']], Http::recorded()->all());
        $this->assertSame(array_values($expected), $sent);
    }

    public function test_researches_are_read_by_id_and_by_site_without_calling_dataforseo(): void
    {
        Http::fake();
        $site = Site::factory()->for($this->team)->create();
        $mine = $this->storedResearch($this->team, $site, now()->subDay());
        $older = $this->storedResearch($this->team, null, now()->subDays(2));
        $foreign = $this->storedResearch(Team::factory()->create(), null, now());
        Sanctum::actingAs($this->user, ['seo:read']);

        $this->getJson("/api/keywords/research/{$mine->id}")->assertOk()
            ->assertJsonPath('data.research_id', $mine->id)->assertJsonPath('data.source', 'cache')
            ->assertJsonPath('data.cost_usd', '0.000000')->assertJsonPath('data.cost_paid_usd', '0.012120')
            ->assertJsonPath('data.keywords.0.keyword', 'desk')->assertJsonPath('data.keywords.0.monthly_searches', null)
            ->assertJsonPath('data.match', 'broad', 'A research stored before the match parameter ran in broad match.');
        $this->getJson("/api/keywords/research/{$foreign->id}")->assertNotFound();

        $this->getJson('/api/keywords/research')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.research_id', $mine->id)->assertJsonPath('data.1.research_id', $older->id);
        $this->getJson("/api/keywords/research?site_id={$site->id}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.research_id', $mine->id)->assertJsonPath('data.0.site_id', $site->id)
            ->assertJsonPath('data.0.cost_usd', '0.012120')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/keywords/research?site_id='.Site::factory()->create()->id)->assertUnprocessable();

        Sanctum::actingAs($this->user, []);
        $this->getJson('/api/keywords/research')->assertForbidden();
        $this->getJson("/api/keywords/research/{$mine->id}")->assertForbidden();
        Http::assertNothingSent();
    }

    private function storedResearch(Team $team, ?Site $site, \DateTimeInterface $checkedAt): KeywordResearch
    {
        $spend = DataForSeoSpend::create(['team_id' => $team->id, 'site_id' => $site?->id, 'endpoint' => KeywordResearchService::ENDPOINT_IDEAS,
            'tasks' => 1, 'row_count' => 1, 'cost_usd' => 0.01212, 'estimated' => false, 'spent_at' => $checkedAt]);
        $research = KeywordResearch::create(['team_id' => $team->id, 'site_id' => $site?->id, 'mode' => 'seeds', 'seed_keywords' => ['desk'],
            'market' => 'fr', 'location_code' => 2250, 'language_code' => 'fr', 'limit' => 100, 'cache_key' => str_repeat('a', 64),
            'items_count' => 1, 'dataforseo_spend_id' => $spend->id, 'checked_at' => $checkedAt]);
        KeywordResearchRow::create(['keyword_research_id' => $research->id, 'keyword' => 'desk', 'seed' => 'desk', 'search_volume' => 10, 'position' => 1]);

        return $research;
    }

    /** @return array<string, mixed> */
    private function item(string $keyword, ?int $volume, ?int $difficulty, ?float $cpc, ?float $competition, ?string $intent, bool $monthly = true): array
    {
        return [
            'se_type' => 'google',
            'keyword' => $keyword,
            'keyword_info' => [
                'competition' => $competition, 'competition_level' => 'HIGH', 'cpc' => $cpc, 'search_volume' => $volume,
                'monthly_searches' => $monthly ? [['year' => 2026, 'month' => 11, 'search_volume' => 2000], ['year' => 2026, 'month' => 10, 'search_volume' => 1800]] : null,
            ],
            'keyword_properties' => ['keyword_difficulty' => $difficulty],
            'search_intent_info' => $intent === null ? null : ['se_type' => 'google', 'main_intent' => $intent, 'foreign_intent' => null],
        ];
    }

    /** @param  list<array<string, mixed>>  $items */
    private function fakeLabs(array $items, float $cost): void
    {
        Http::fake(fn (Request $request) => Http::response(['status_code' => 20000, 'cost' => $cost, 'tasks' => [[
            'id' => 'labs-'.count(Http::recorded()), 'status_code' => 20000, 'status_message' => 'Ok.', 'cost' => $cost,
            'data' => $request->data()[0],
            'result' => [['total_count' => 5000, 'items_count' => count($items), 'items' => $items]],
        ]]]));
    }
}
