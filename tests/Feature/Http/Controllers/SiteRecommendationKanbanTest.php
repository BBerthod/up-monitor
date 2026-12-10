<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\RecommendationLevel;
use App\Models\Site;
use App\Models\SiteRecommendation;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SiteRecommendationKanbanTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(PreventRequestForgery::class);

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
    }

    private function fakeVikunja(int $taskStatus = 200): void
    {
        Http::fake([
            'vikunja.test/api/v1/projects/*/views' => Http::response([['id' => 56, 'view_kind' => 'kanban', 'title' => 'Kanban']]),
            'vikunja.test/api/v1/projects/*/views/*/buckets/*/tasks' => Http::response(['task_id' => 555]),
            'vikunja.test/api/v1/projects/*/views/*/buckets' => Http::response([['id' => 53, 'title' => 'À faire']]),
            'vikunja.test/api/v1/projects/*/tasks' => Http::response(['id' => 555, 'title' => 'card'], $taskStatus),
            'vikunja.test/api/v1/tasks/*/labels' => Http::response(['label_id' => 12]),
            '*' => Http::response([], 200),
        ]);
    }

    private function recommendation(array $attributes = []): SiteRecommendation
    {
        return SiteRecommendation::factory()->forSite($this->site)->impact(RecommendationLevel::HIGH)->create($attributes + [
            'title' => 'Thin category pages',
            'detail' => 'Detail <b>text</b>',
            'evidence' => 'Seen on 12 pages',
        ]);
    }

    public function test_creates_a_card_and_stores_its_id(): void
    {
        $this->fakeVikunja();
        $rec = $this->recommendation();

        $this->from(route('week.index'))
            ->post(route('recommendations.kanban', $rec))
            ->assertRedirect(route('week.index'))
            ->assertSessionHas('success');

        $this->assertSame(555, $rec->fresh()->vikunja_task_id);

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/projects/13/tasks') || $request->method() !== 'PUT') {
                return false;
            }

            return $request['title'] === '[alpha] Thin category pages'
                && $request['priority'] === 4
                && str_contains($request['description'], 'Seen on 12 pages')
                && str_contains($request['description'], 'Detail &lt;b&gt;text&lt;/b&gt;')
                && str_contains($request['description'], route('sites.show', $this->site));
        });

        // Same decoration as an insight card: the Claude label and the "À faire" column.
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/tasks/555/labels') && $request['label_id'] === 12);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/buckets/53/tasks'));
    }

    public function test_priority_follows_the_impact(): void
    {
        $this->fakeVikunja();
        $low = $this->recommendation(['title' => 'Low one', 'impact' => 'low']);

        $this->post(route('recommendations.kanban', $low))->assertSessionHas('success');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/projects/13/tasks') && $request['priority'] === 2);
    }

    public function test_board_mode_files_the_card_in_the_board_project(): void
    {
        config()->set('vikunja.board_project_id', 99);
        $this->fakeVikunja();
        $rec = $this->recommendation();

        $this->post(route('recommendations.kanban', $rec))->assertSessionHas('success');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/projects/99/tasks'));
    }

    public function test_a_second_click_creates_nothing(): void
    {
        $this->fakeVikunja();
        $rec = $this->recommendation(['vikunja_task_id' => 42]);

        $this->post(route('recommendations.kanban', $rec))->assertSessionHas('success');

        Http::assertNothingSent();
        $this->assertSame(42, $rec->fresh()->vikunja_task_id);
    }

    public function test_repeated_clicks_create_a_single_card(): void
    {
        $this->fakeVikunja();
        $rec = $this->recommendation();

        $this->post(route('recommendations.kanban', $rec));
        $this->post(route('recommendations.kanban', $rec));

        $created = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/projects/13/tasks'));
        $this->assertCount(1, $created);
    }

    public function test_not_configured_flashes_an_error_without_calling_vikunja(): void
    {
        config()->set('vikunja.enabled', false);
        $this->fakeVikunja();
        $rec = $this->recommendation();

        $this->post(route('recommendations.kanban', $rec))->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertNull($rec->fresh()->vikunja_task_id);
    }

    public function test_a_vikunja_failure_flashes_an_error_and_keeps_the_recommendation_unlinked(): void
    {
        $this->fakeVikunja(500);
        $rec = $this->recommendation();

        $this->post(route('recommendations.kanban', $rec))->assertSessionHas('error');

        $this->assertNull($rec->fresh()->vikunja_task_id);
    }

    public function test_another_team_recommendation_is_not_found(): void
    {
        // Created first: a new site queues a Vikunja project mapping that would be recorded.
        $foreign = SiteRecommendation::factory()->create();
        $this->fakeVikunja();

        $this->post(route('recommendations.kanban', $foreign))->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_requires_auth(): void
    {
        auth()->logout();
        $rec = $this->recommendation();

        $this->post(route('recommendations.kanban', $rec))->assertRedirect(route('login'));
    }

    public function test_week_and_site_pages_tell_when_the_kanban_is_on(): void
    {
        $this->get(route('week.index'))->assertInertia(fn ($page) => $page->where('kanbanEnabled', true)->where('kanbanProvider', 'vikunja'));
        $this->get(route('sites.show', $this->site))->assertInertia(fn ($page) => $page->where('kanbanEnabled', true)->where('kanbanProvider', 'vikunja'));

        config()->set('vikunja.enabled', false);

        $this->get(route('week.index'))->assertInertia(fn ($page) => $page->where('kanbanEnabled', false)->where('kanbanProvider', null));
    }
}
