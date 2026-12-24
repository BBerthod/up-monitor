<?php

namespace Tests\Feature\Services\Serp;

use App\Models\SerpSnapshot;
use App\Models\SerpTask;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Services\Serp\DataForSeoProvider;
use App\Services\Serp\SerpResultRecorder;
use App\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SerpDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.dataforseo.login' => 'test-login', 'services.dataforseo.password' => 'test-password']);
        CircuitBreaker::reset('dataforseo');
        Http::preventStrayRequests();
    }

    public function test_feature_blocks_are_kept_and_exposed_by_the_latest_snapshot(): void
    {
        $keyword = TrackedKeyword::factory()->for(Site::factory()->create(['primary_domain' => 'example.com']))->create();
        $this->fakeItems([
            ['type' => 'ai_overview', 'rank_group' => 1, 'rank_absolute' => 1,
                'references' => [['domain' => 'example.com', 'url' => 'https://example.com/guide', 'title' => 'Our guide', 'source' => 'Example']],
                'items' => [['type' => 'ai_overview_element', 'references' => [
                    ['domain' => 'other.test', 'url' => 'https://other.test/a', 'title' => 'Other'],
                    ['domain' => 'example.com', 'url' => 'https://example.com/guide', 'title' => 'Duplicate'],
                ]]]],
            ['type' => 'organic', 'rank_group' => 1, 'rank_absolute' => 2, 'domain' => 'competitor.test', 'url' => 'https://competitor.test/', 'title' => 'Competitor'],
            ['type' => 'people_also_ask', 'rank_group' => 1, 'rank_absolute' => 3, 'items' => [
                ['type' => 'people_also_ask_element', 'title' => 'Is it useful?', 'expanded_element' => [
                    ['type' => 'people_also_ask_expanded_element', 'url' => 'https://answers.test/useful', 'domain' => 'answers.test', 'title' => 'Usefulness'],
                ]],
                ['type' => 'people_also_ask_element', 'title' => 'How much?'],
                ['type' => 'people_also_ask_element'],
            ]],
            ['type' => 'video', 'rank_group' => 1, 'rank_absolute' => 4, 'items' => [
                ['type' => 'video_element', 'title' => 'Video', 'url' => 'https://www.youtube.com/watch?v=1', 'source' => 'YouTube', 'timestamp' => '2026-11-01 10:00:00 +00:00'],
            ]],
            ['type' => 'popular_products', 'rank_group' => 1, 'rank_absolute' => 5, 'items' => [
                ['type' => 'popular_products_element', 'title' => 'Desk', 'url' => 'https://shop.test/desk', 'seller' => 'Shop', 'price' => ['current' => 199.9, 'currency' => 'EUR']],
            ]],
        ]);

        $snapshot = app(SerpResultRecorder::class)->record(SerpTask::factory()->for($keyword)->create(), app(DataForSeoProvider::class)->fetch('test-id'));

        $this->assertTrue($snapshot->ai_overview_cites_us, 'A block-level reference now counts as a citation.');
        Sanctum::actingAs(User::factory()->create(['team_id' => $keyword->site->team_id]), ['seo:read']);
        $this->getJson("/api/tracked-keywords/{$keyword->id}/serp/latest")->assertOk()
            ->assertJsonPath('data.ai_overview.references', [
                ['domain' => 'example.com', 'url' => 'https://example.com/guide', 'title' => 'Our guide', 'source' => 'Example'],
                ['domain' => 'other.test', 'url' => 'https://other.test/a', 'title' => 'Other', 'source' => null],
            ])
            ->assertJsonPath('data.people_also_ask', [
                ['question' => 'Is it useful?', 'rank_absolute' => 3, 'url' => 'https://answers.test/useful', 'domain' => 'answers.test', 'title' => 'Usefulness'],
                ['question' => 'How much?', 'rank_absolute' => 3, 'url' => null, 'domain' => null, 'title' => null],
            ])
            ->assertJsonPath('data.videos', [
                ['block' => 'video', 'rank_absolute' => 4, 'title' => 'Video', 'url' => 'https://www.youtube.com/watch?v=1', 'domain' => 'www.youtube.com', 'source' => 'YouTube', 'timestamp' => '2026-11-01 10:00:00 +00:00'],
            ])
            ->assertJsonPath('data.shopping', [
                ['block' => 'popular_products', 'rank_absolute' => 5, 'title' => 'Desk', 'url' => 'https://shop.test/desk', 'domain' => 'shop.test', 'seller' => 'Shop', 'price' => 199.9, 'currency' => 'EUR'],
            ]);
    }

    public function test_snapshot_without_blocks_exposes_empty_lists_and_a_legacy_snapshot_exposes_null(): void
    {
        $keyword = TrackedKeyword::factory()->for(Site::factory()->create(['primary_domain' => 'example.com']))->create();
        Sanctum::actingAs(User::factory()->create(['team_id' => $keyword->site->team_id]), ['seo:read']);
        $url = "/api/tracked-keywords/{$keyword->id}/serp/latest";

        SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDay(), 'has_ai_overview' => true, 'serp_details' => null]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.ai_overview', ['references' => null])
            ->assertJsonPath('data.people_also_ask', null)->assertJsonPath('data.videos', null)->assertJsonPath('data.shopping', null);

        $this->fakeItems([['type' => 'organic', 'rank_group' => 1, 'rank_absolute' => 1, 'domain' => 'example.com', 'url' => 'https://example.com/', 'title' => 'Us']]);
        app(SerpResultRecorder::class)->record(SerpTask::factory()->for($keyword)->create(), app(DataForSeoProvider::class)->fetch('test-id'));
        $this->getJson($url)->assertOk()->assertJsonPath('data.ai_overview', null)
            ->assertJsonPath('data.people_also_ask', [])->assertJsonPath('data.videos', [])->assertJsonPath('data.shopping', []);
    }

    public function test_the_keyword_list_does_not_carry_the_blocks(): void
    {
        $keyword = TrackedKeyword::factory()->for(Site::factory()->create())->create();
        SerpSnapshot::factory()->for($keyword)->create(['serp_details' => ['people_also_ask' => [['question' => 'Q']]]]);
        Sanctum::actingAs(User::factory()->create(['team_id' => $keyword->site->team_id]), ['seo:read']);

        $response = $this->getJson("/api/sites/{$keyword->site_id}/tracked-keywords")->assertOk();
        $this->assertArrayNotHasKey('people_also_ask', $response->json('data.0.latest_serp') ?? []);
    }

    /** @param  list<array<string, mixed>>  $items */
    private function fakeItems(array $items): void
    {
        Http::fake(fn () => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [
            ['datetime' => now()->utc()->format('Y-m-d H:i:s P'), 'keyword' => 'standing desk', 'items' => $items],
        ]]]]));
    }
}
