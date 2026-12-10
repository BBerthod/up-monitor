<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\RecommendationLevel;
use App\Http\Resources\SiteRecommendationResource;
use App\Models\Site;
use App\Models\SiteRecommendation;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The recommendation card goes to Tascinx when the team uses it, to Vikunja otherwise. */
class SiteRecommendationTascinxTest extends TestCase
{
    use RefreshDatabase;

    private const ITEM = '01990000-0000-7000-8000-0000000000a1';

    private Team $team;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(PreventRequestForgery::class);

        config()->set('tascinx.enabled', true);
        config()->set('tascinx.base_url', 'https://tascinx.example.com');
        config()->set('tascinx.service_key', 'test-service-key');
        config()->set('tascinx.board_id', '01990000-0000-7000-8000-0000000000b1');
        config()->set('vikunja.enabled', true);
        config()->set('vikunja.token', 'tk_test');
        config()->set('vikunja.base_url', 'https://vikunja.test/api/v1');
        config()->set('vikunja.board_project_id', 0);
        config()->set('vikunja.labels.claude', 12);
        config()->set('vikunja.buckets.todo', 'À faire');
        Cache::flush();

        $this->team = Team::factory()->create();
        $this->actingAs(User::factory()->create(['team_id' => $this->team->id, 'role' => 'member']));
        $this->site = Site::factory()->for($this->team)->create(['alias' => 'alpha', 'vikunja_project_id' => 13]);

        $data = ['item_id' => self::ITEM];
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => json_encode($data)]], 'structuredContent' => $data]];
        Http::fake([
            'tascinx.example.com/mcp' => Http::response("event: message\ndata: ".json_encode($message)."\n\n", 200, ['Content-Type' => 'text/event-stream']),
            'vikunja.test/api/v1/projects/*/views' => Http::response([['id' => 56, 'view_kind' => 'kanban', 'title' => 'Kanban']]),
            'vikunja.test/api/v1/projects/*/views/*/buckets/*/tasks' => Http::response(['task_id' => 555]),
            'vikunja.test/api/v1/projects/*/views/*/buckets' => Http::response([['id' => 53, 'title' => 'À faire']]),
            'vikunja.test/api/v1/projects/*/tasks' => Http::response(['id' => 555, 'title' => 'card']),
            'vikunja.test/api/v1/tasks/*/labels' => Http::response(['label_id' => 12]),
            '*' => Http::response([], 200),
        ]);
    }

    private function recommendation(array $attributes = []): SiteRecommendation
    {
        return SiteRecommendation::factory()->forSite($this->site)->impact(RecommendationLevel::HIGH)->create($attributes + [
            'title' => 'Thin category pages',
            'detail' => 'Detail text',
            'evidence' => 'Seen on 12 pages',
        ]);
    }

    private function tascinxCreations(): array
    {
        return collect(Http::recorded())
            ->map(fn (array $pair): array => json_decode($pair[0]->body(), true) ?? [])
            ->filter(fn (array $body): bool => ($body['params']['name'] ?? null) === 'create_item')
            ->values()
            ->all();
    }

    private function vikunjaCreations(): int
    {
        return count(Http::recorded(fn (ClientRequest $request) => str_ends_with($request->url(), '/projects/13/tasks')));
    }

    public function test_tascinx_enabled_creates_a_tascinx_card_and_stores_its_id(): void
    {
        $rec = $this->recommendation();

        $this->from(route('week.index'))
            ->post(route('recommendations.kanban', $rec))
            ->assertRedirect(route('week.index'))
            ->assertSessionHas('success');

        $fresh = $rec->fresh();
        $this->assertSame(self::ITEM, $fresh->tascinx_item_id);
        $this->assertNull($fresh->vikunja_task_id);
        $this->assertSame(0, $this->vikunjaCreations());

        $creations = $this->tascinxCreations();
        $this->assertCount(1, $creations);
        $arguments = $creations[0]['params']['arguments'];
        $this->assertSame('[alpha] Thin category pages', $arguments['title']);
        $this->assertSame(3, $arguments['priority']);
        $this->assertStringContainsString('Seen on 12 pages', $arguments['body']);
        $this->assertStringContainsString(route('sites.show', $this->site), $arguments['body']);
    }

    public function test_a_team_that_switched_tascinx_off_gets_a_vikunja_card(): void
    {
        $this->team->update(['settings' => ['tascinx_enabled' => false]]);
        $rec = $this->recommendation();

        $this->post(route('recommendations.kanban', $rec))->assertSessionHas('success');

        $fresh = $rec->fresh();
        $this->assertSame(555, $fresh->vikunja_task_id);
        $this->assertNull($fresh->tascinx_item_id);
        $this->assertSame([], $this->tascinxCreations());
    }

    public function test_a_recommendation_with_a_tascinx_card_gets_nothing_more(): void
    {
        $rec = $this->recommendation(['tascinx_item_id' => self::ITEM]);

        $this->post(route('recommendations.kanban', $rec))->assertSessionHas('success');

        $this->assertSame([], $this->tascinxCreations());
        $this->assertSame(0, $this->vikunjaCreations());
    }

    public function test_a_recommendation_with_a_vikunja_card_gets_no_tascinx_card(): void
    {
        $rec = $this->recommendation(['vikunja_task_id' => 42]);

        $this->post(route('recommendations.kanban', $rec))->assertSessionHas('success');

        $this->assertSame([], $this->tascinxCreations());
        $this->assertSame(0, $this->vikunjaCreations());
        $this->assertNull($rec->fresh()->tascinx_item_id);
    }

    public function test_repeated_clicks_create_a_single_tascinx_card(): void
    {
        $rec = $this->recommendation();

        $this->post(route('recommendations.kanban', $rec));
        $this->post(route('recommendations.kanban', $rec));

        $this->assertCount(1, $this->tascinxCreations());
    }

    public function test_a_tascinx_failure_flashes_an_error_and_keeps_the_recommendation_unlinked(): void
    {
        // The first stub wins, so the refusal comes from another host.
        Http::fake(['*' => Http::response(['error' => 'unauthorized'], 401)]);
        config()->set('tascinx.base_url', 'https://other.example.com');
        $rec = $this->recommendation();

        $this->post(route('recommendations.kanban', $rec))->assertSessionHas('error');

        $this->assertNull($rec->fresh()->tascinx_item_id);
        $this->assertSame(0, $this->vikunjaCreations());
    }

    public function test_the_pages_name_the_provider(): void
    {
        $this->get(route('week.index'))->assertInertia(fn ($page) => $page->where('kanbanEnabled', true)->where('kanbanProvider', 'tascinx'));
        $this->get(route('sites.show', $this->site))->assertInertia(fn ($page) => $page->where('kanbanEnabled', true)->where('kanbanProvider', 'tascinx'));

        $this->team->update(['settings' => ['tascinx_enabled' => false]]);
        // A real request loads the team afresh; the acting user would keep the old settings.
        $this->actingAs(User::query()->where('team_id', $this->team->id)->firstOrFail());

        $this->get(route('week.index'))->assertInertia(fn ($page) => $page->where('kanbanEnabled', true)->where('kanbanProvider', 'vikunja'));
        $this->get(route('sites.show', $this->site))->assertInertia(fn ($page) => $page->where('kanbanEnabled', true)->where('kanbanProvider', 'vikunja'));

        config()->set('vikunja.enabled', false);

        $this->get(route('week.index'))->assertInertia(fn ($page) => $page->where('kanbanEnabled', false)->where('kanbanProvider', null));
        $this->get(route('sites.show', $this->site))->assertInertia(fn ($page) => $page->where('kanbanEnabled', false)->where('kanbanProvider', null));
    }

    public function test_the_resource_exposes_the_card(): void
    {
        $request = Request::create('/');

        $none = (new SiteRecommendationResource($this->recommendation(['title' => 'No card'])))->toArray($request);
        $this->assertNull($none['card']);
        $this->assertNull($none['tascinx_item_id']);

        $tascinx = (new SiteRecommendationResource($this->recommendation(['title' => 'On Tascinx', 'tascinx_item_id' => self::ITEM])))->toArray($request);
        $this->assertSame(['provider' => 'tascinx', 'id' => self::ITEM, 'url' => null], $tascinx['card']);
        $this->assertSame(self::ITEM, $tascinx['tascinx_item_id']);

        $vikunja = (new SiteRecommendationResource($this->recommendation(['title' => 'On Vikunja', 'vikunja_task_id' => 42])))->toArray($request);
        $this->assertSame(['provider' => 'vikunja', 'id' => 42, 'url' => null], $vikunja['card']);
        $this->assertSame(42, $vikunja['vikunja_task_id']);
    }
}
