<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\RecommendationLevel;
use App\Models\Site;
use App\Models\SiteRecommendation;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteRecommendationControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    private function actingUserAndSite(): array
    {
        $team = Team::factory()->create();
        $this->actingAs(User::factory()->create(['team_id' => $team->id, 'role' => 'member']));
        $site = Site::factory()->for($team)->create(['alias' => 'alpha', 'primary_domain' => 'example.com', 'domains' => ['example.com']]);

        return [$team, $site];
    }

    public function test_requires_auth(): void
    {
        $rec = SiteRecommendation::factory()->create();

        $this->patch(route('recommendations.update', $rec), ['status' => 'done'])->assertRedirect(route('login'));
        $this->get(route('week.index'))->assertRedirect(route('login'));
    }

    public function test_update_changes_the_status_only(): void
    {
        [, $site] = $this->actingUserAndSite();
        $rec = SiteRecommendation::factory()->forSite($site)->create(['title' => 'keep me']);

        $this->from(route('week.index'))
            ->patch(route('recommendations.update', $rec), ['status' => 'done', 'title' => 'hacked'])
            ->assertRedirect(route('week.index'))
            ->assertSessionHas('success');

        $rec->refresh();
        $this->assertSame('done', $rec->status->value);
        $this->assertNotNull($rec->status_changed_at);
        $this->assertSame('keep me', $rec->title);
    }

    public function test_update_validates_the_status(): void
    {
        [, $site] = $this->actingUserAndSite();
        $rec = SiteRecommendation::factory()->forSite($site)->create();

        $this->patch(route('recommendations.update', $rec), ['status' => 'archived'])->assertSessionHasErrors('status');
        $this->assertSame('open', $rec->fresh()->status->value);
    }

    public function test_update_of_another_team_recommendation_is_not_found(): void
    {
        $this->actingUserAndSite();
        $foreign = SiteRecommendation::factory()->create();

        $this->patch(route('recommendations.update', $foreign), ['status' => 'done'])->assertNotFound();
        $this->assertSame('open', $foreign->fresh()->status->value);
    }

    public function test_week_page_renders_the_summary(): void
    {
        [, $site] = $this->actingUserAndSite();
        SiteRecommendation::factory()->forSite($site)->impact(RecommendationLevel::HIGH)->create(['title' => 'top problem']);
        SiteRecommendation::factory()->create(['title' => 'foreign']);

        $this->get(route('week.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Week')
                ->where('kanbanEnabled', false)
                ->has('summary.problems', 1)
                ->where('summary.problems.0.title', 'top problem')
                ->where('summary.problems.0.site_alias', 'alpha')
                ->where('summary.counts.open_problems', 1)
                ->where('summary.sites.0.name', 'alpha')
                ->has('summary.sites.0.recommendations', 1)
                ->where('summary.sites.0.recommendations.0.title', 'top problem')
                ->where('summary.last_run', null));
    }

    public function test_week_page_for_a_user_without_a_team(): void
    {
        $this->actingAs(User::factory()->create(['team_id' => null]));

        $this->get(route('week.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Week')
                ->where('summary.counts.open_problems', 0)
                ->where('summary.problems', [])
                ->where('kanbanEnabled', false));
    }

    public function test_site_page_exposes_its_recommendations_ranked(): void
    {
        [$team, $site] = $this->actingUserAndSite();
        $other = Site::factory()->for($team)->create();

        SiteRecommendation::factory()->forSite($site)->impact(RecommendationLevel::LOW)->create(['title' => 'minor']);
        SiteRecommendation::factory()->forSite($site)->impact(RecommendationLevel::HIGH)->create(['title' => 'major']);
        SiteRecommendation::factory()->forSite($site)->done()->impact(null)->create(['title' => 'closed']);
        SiteRecommendation::factory()->forSite($other)->create(['title' => 'other site']);
        SiteRecommendation::factory()->create(['title' => 'other team']);

        $this->get(route('sites.show', $site))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('recommendations', 3)
                ->where('recommendations.0.title', 'major')
                ->where('recommendations.1.title', 'minor')
                ->where('recommendations.2.title', 'closed')
                ->where('recommendations.2.status', 'done')
                ->where('recommendations.0.site_alias', 'alpha')
                ->where('kanbanEnabled', false));
    }
}
