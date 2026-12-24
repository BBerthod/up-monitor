<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Site;
use App\Models\SiteMilestone;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteMilestoneControllerTest extends TestCase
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
        $user = User::factory()->create(['team_id' => $team->id, 'role' => 'member']);
        $this->actingAs($user);
        $site = Site::factory()->for($team)->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);

        return [$team, $site];
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'occurred_on' => '2026-10-15',
            'category' => 'content',
            'title' => 'Rewrote the category pages',
        ], $overrides);
    }

    public function test_requires_auth(): void
    {
        $site = Site::factory()->create();

        $this->post(route('sites.milestones.store', $site), $this->payload())->assertRedirect(route('login'));
    }

    public function test_store_creates_a_milestone_for_the_site(): void
    {
        [$team, $site] = $this->actingUserAndSite();

        $this->from(route('sites.show', $site))
            ->post(route('sites.milestones.store', $site), $this->payload(['detail' => 'Context']))
            ->assertRedirect(route('sites.show', $site))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('site_milestones', [
            'team_id' => $team->id,
            'site_id' => $site->id,
            'title' => 'Rewrote the category pages',
            'status' => 'confirmed',
            'origin' => 'manual',
        ]);
    }

    public function test_store_can_create_a_milestone_shared_by_all_sites(): void
    {
        [$team, $site] = $this->actingUserAndSite();

        $this->post(route('sites.milestones.store', $site), $this->payload(['global' => true]))->assertRedirect();

        $this->assertDatabaseHas('site_milestones', ['team_id' => $team->id, 'site_id' => null]);
    }

    public function test_store_validates_the_payload(): void
    {
        [, $site] = $this->actingUserAndSite();

        $this->post(route('sites.milestones.store', $site), ['category' => 'nope', 'ended_on' => 'x'])
            ->assertSessionHasErrors(['occurred_on', 'category', 'title', 'ended_on']);

        $this->post(route('sites.milestones.store', $site), $this->payload(['ended_on' => '2026-10-01']))
            ->assertSessionHasErrors('ended_on');

        $this->assertDatabaseCount('site_milestones', 0);
    }

    public function test_store_on_another_team_site_is_not_found(): void
    {
        $this->actingUserAndSite();
        $foreign = Site::factory()->for(Team::factory()->create())->create();

        $this->post(route('sites.milestones.store', $foreign), $this->payload())->assertNotFound();

        $this->assertDatabaseCount('site_milestones', 0);
    }

    public function test_update_confirms_a_proposed_milestone(): void
    {
        [, $site] = $this->actingUserAndSite();
        $milestone = SiteMilestone::factory()->forSite($site)->proposed()->create();

        $this->patch(route('milestones.update', $milestone), ['status' => 'confirmed'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('confirmed', $milestone->fresh()->status->value);
    }

    public function test_update_of_another_team_milestone_is_not_found(): void
    {
        $this->actingUserAndSite();
        $foreign = SiteMilestone::factory()->proposed()->create();

        $this->patch(route('milestones.update', $foreign), ['status' => 'confirmed'])->assertNotFound();

        $this->assertSame('proposed', $foreign->fresh()->status->value);
    }

    public function test_destroy_deletes_the_milestone(): void
    {
        [, $site] = $this->actingUserAndSite();
        $milestone = SiteMilestone::factory()->forSite($site)->create();

        $this->delete(route('milestones.destroy', $milestone))->assertRedirect();

        $this->assertDatabaseMissing('site_milestones', ['id' => $milestone->id]);
    }

    public function test_destroy_of_another_team_milestone_is_not_found(): void
    {
        $this->actingUserAndSite();
        $foreign = SiteMilestone::factory()->create();

        $this->delete(route('milestones.destroy', $foreign))->assertNotFound();

        $this->assertDatabaseHas('site_milestones', ['id' => $foreign->id]);
    }

    public function test_show_exposes_site_and_global_milestones_newest_first(): void
    {
        [$team, $site] = $this->actingUserAndSite();
        $otherSite = Site::factory()->for($team)->create();

        SiteMilestone::factory()->forSite($site)->create(['occurred_on' => '2026-10-01', 'title' => 'older']);
        SiteMilestone::factory()->forSite($site)->proposed()->create(['occurred_on' => '2026-10-20', 'title' => 'proposed']);
        SiteMilestone::factory()->create(['team_id' => $team->id, 'occurred_on' => '2026-10-10', 'title' => 'global']);
        SiteMilestone::factory()->forSite($otherSite)->create(['title' => 'other site']);
        SiteMilestone::factory()->create(['title' => 'other team global']);

        $this->get(route('sites.show', $site))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('milestones', 3)
                ->where('milestones.0.title', 'proposed')
                ->where('milestones.0.status', 'proposed')
                ->where('milestones.1.title', 'global')
                ->where('milestones.1.is_global', true)
                ->where('milestones.2.title', 'older'));
    }
}
