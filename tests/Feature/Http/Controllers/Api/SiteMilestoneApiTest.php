<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Enums\MilestoneOrigin;
use App\Enums\MilestoneStatus;
use App\Models\Site;
use App\Models\SiteMilestone;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SiteMilestoneApiTest extends TestCase
{
    use RefreshDatabase;

    private function userWithSite(): array
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $site = Site::factory()->for($team)->create();

        return [$user, $site];
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'occurred_on' => '2026-10-15',
            'category' => 'content',
            'title' => 'Rewrote the category pages',
        ], $overrides);
    }

    public function test_bing_series_is_loaded_once_per_page(): void
    {
        $site = \App\Models\Site::factory()->create();
        $user = \App\Models\User::factory()->create(['team_id' => $site->team_id]);
        \Laravel\Sanctum\Sanctum::actingAs($user, ['seo:read']);
        $make = fn () => \App\Models\SiteMilestone::factory()->forSite($site)->create(['occurred_on' => now()->subDays(40)->toDateString(), 'expected_metric' => 'ctr']);
        $make();
        $count = function () use ($site): int {
            \Illuminate\Support\Facades\DB::enableQueryLog();
            \Illuminate\Support\Facades\DB::flushQueryLog();
            $response = $this->getJson(route('api.sites.milestones.index', $site))->assertOk();
            $queries = \Illuminate\Support\Facades\DB::getQueryLog();
            \Illuminate\Support\Facades\DB::disableQueryLog();
            $response->assertJsonPath('data.0.bing_impact.metric', 'ctr')
                ->assertJsonPath('data.0.bing_impact.verdict', 'unreadable');

            return count(array_filter($queries, fn ($q) => str_contains($q['query'], 'seo_daily')));
        };
        $this->assertSame(1, $count());
        $make();
        $make();
        $this->assertSame(1, $count());
    }

    public function test_seo_reader_can_read_bing_impact(): void
    {
        $site = \App\Models\Site::factory()->create();
        $user = \App\Models\User::factory()->create(['team_id' => $site->team_id]);
        \App\Models\SiteMilestone::factory()->forSite($site)->create(['occurred_on' => now()->subDays(40)->toDateString(), 'expected_metric' => 'ctr']);
        \Laravel\Sanctum\Sanctum::actingAs($user, ['seo:read']);
        $this->getJson(route('api.sites.milestones.index', $site))->assertOk()
            ->assertJsonPath('data.0.bing_impact.metric', 'ctr')
            ->assertJsonPath('data.0.bing_impact.impression_swing', false);
    }

    public function test_requires_authentication(): void
    {
        $site = Site::factory()->create();

        $this->getJson(route('api.sites.milestones.index', $site))->assertUnauthorized();
    }

    public function test_lists_site_and_global_milestones_newest_first(): void
    {
        [$user, $site] = $this->userWithSite();
        $other = Site::factory()->for($user->team)->create();

        SiteMilestone::factory()->forSite($site)->create(['occurred_on' => '2026-10-01', 'title' => 'older']);
        SiteMilestone::factory()->forSite($site)->create(['occurred_on' => '2026-10-20', 'title' => 'newer']);
        SiteMilestone::factory()->create(['team_id' => $user->team_id, 'occurred_on' => '2026-10-10', 'title' => 'global']);
        SiteMilestone::factory()->forSite($other)->create(['title' => 'other site']);
        SiteMilestone::factory()->create(['occurred_on' => '2026-10-10', 'title' => 'other team global']);

        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson(route('api.sites.milestones.index', $site));

        $response->assertOk();
        $this->assertSame(['newer', 'global', 'older'], array_column($response->json('data'), 'title'));
        $this->assertTrue($response->json('data.1.is_global'));
    }

    public function test_list_can_exclude_global_and_filter_by_dates_and_status(): void
    {
        [$user, $site] = $this->userWithSite();

        SiteMilestone::factory()->forSite($site)->create(['occurred_on' => '2026-09-01', 'title' => 'september']);
        SiteMilestone::factory()->forSite($site)->create(['occurred_on' => '2026-10-10', 'title' => 'october']);
        SiteMilestone::factory()->forSite($site)->proposed()->create(['occurred_on' => '2026-10-12', 'title' => 'proposed']);
        SiteMilestone::factory()->forSite($site)->create([
            'occurred_on' => '2026-09-20', 'ended_on' => '2026-10-05', 'title' => 'ranged',
        ]);
        SiteMilestone::factory()->create(['team_id' => $user->team_id, 'occurred_on' => '2026-10-11', 'title' => 'global']);

        Sanctum::actingAs($user, ['*']);

        $titles = fn (array $query): array => array_column(
            $this->getJson(route('api.sites.milestones.index', ['site' => $site] + $query))->assertOk()->json('data'),
            'title',
        );

        $this->assertSame(['proposed', 'october', 'ranged', 'september'], $titles(['include_global' => 0]));
        $this->assertSame(['proposed', 'global', 'october', 'ranged'], $titles(['from' => '2026-10-01']));
        $this->assertSame(['ranged', 'september'], $titles(['to' => '2026-10-02', 'include_global' => false]));
        $this->assertSame(['proposed'], $titles(['status' => 'proposed']));
    }

    public function test_creates_a_milestone_for_the_site(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson(route('api.sites.milestones.store', $site), $this->payload([
            'ended_on' => '2026-10-20',
            'expected_metric' => 'clicks',
            'confidence' => 'high',
            'source' => 'PR #12',
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.site_id', $site->id)
            ->assertJsonPath('data.is_global', false)
            ->assertJsonPath('data.origin', 'manual')
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.occurred_on', '2026-10-15')
            ->assertJsonPath('data.expected_metric', 'clicks');
        $this->assertDatabaseHas('site_milestones', ['team_id' => $user->team_id, 'site_id' => $site->id]);
    }

    public function test_creates_a_global_milestone(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['*']);

        $this->postJson(route('api.sites.milestones.store', $site), $this->payload(['global' => true, 'category' => 'google']))
            ->assertCreated()
            ->assertJsonPath('data.site_id', null)
            ->assertJsonPath('data.is_global', true);

        $this->assertDatabaseHas('site_milestones', ['team_id' => $user->team_id, 'site_id' => null, 'category' => 'google']);
    }

    public function test_rejects_unknown_enum_values_and_inverted_dates(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['*']);

        $this->postJson(route('api.sites.milestones.store', $site), $this->payload(['category' => 'nope']))
            ->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->postJson(route('api.sites.milestones.store', $site), $this->payload(['expected_metric' => 'nope']))
            ->assertUnprocessable()->assertJsonValidationErrors('expected_metric');
        $this->postJson(route('api.sites.milestones.store', $site), $this->payload(['ended_on' => '2026-10-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('ended_on');
        $this->postJson(route('api.sites.milestones.store', $site), $this->payload(['title' => str_repeat('a', 256)]))
            ->assertUnprocessable()->assertJsonValidationErrors('title');
    }

    public function test_batch_creates_then_updates_by_import_key(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['*']);

        $items = [
            $this->payload(['import_key' => 'k1', 'title' => 'first']),
            $this->payload(['import_key' => 'k2', 'title' => 'second', 'global' => true]),
            $this->payload(['title' => 'no key']),
        ];

        $this->postJson(route('api.sites.milestones.batch', $site), ['milestones' => $items])
            ->assertOk()->assertExactJson(['created' => 3, 'updated' => 0]);

        $items[0]['title'] = 'first, edited';

        $this->postJson(route('api.sites.milestones.batch', $site), ['milestones' => array_slice($items, 0, 2)])
            ->assertOk()->assertExactJson(['created' => 0, 'updated' => 2]);

        $this->assertSame(3, SiteMilestone::count());
        $this->assertDatabaseHas('site_milestones', ['import_key' => 'k1', 'title' => 'first, edited', 'site_id' => $site->id]);
        $this->assertDatabaseHas('site_milestones', ['import_key' => 'k2', 'site_id' => null]);
    }

    public function test_batch_is_limited_to_200_and_validates_each_item(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['*']);

        $this->postJson(route('api.sites.milestones.batch', $site), ['milestones' => array_fill(0, 201, $this->payload())])
            ->assertUnprocessable()->assertJsonValidationErrors('milestones');
        $this->postJson(route('api.sites.milestones.batch', $site), ['milestones' => [
            $this->payload(),
            $this->payload(['category' => 'nope']),
            $this->payload(['ended_on' => '2026-01-01']),
        ]])->assertUnprocessable()->assertJsonValidationErrors(['milestones.1.category', 'milestones.2.ended_on']);
        $this->assertSame(0, SiteMilestone::count());
    }

    public function test_patch_validates_a_proposed_milestone(): void
    {
        [$user, $site] = $this->userWithSite();
        $milestone = SiteMilestone::factory()->forSite($site)->proposed()->create(['origin' => MilestoneOrigin::DEPLOY->value]);
        Sanctum::actingAs($user, ['*']);

        $this->patchJson(route('api.milestones.update', $milestone), ['status' => 'confirmed', 'title' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.title', 'Renamed');

        $this->assertSame(MilestoneStatus::CONFIRMED, $milestone->fresh()->status);
    }

    public function test_patch_rejects_an_end_before_the_stored_start(): void
    {
        [$user, $site] = $this->userWithSite();
        $milestone = SiteMilestone::factory()->forSite($site)->create(['occurred_on' => '2026-10-10']);
        Sanctum::actingAs($user, ['*']);

        $this->patchJson(route('api.milestones.update', $milestone), ['ended_on' => '2026-10-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('ended_on');
        $this->patchJson(route('api.milestones.update', $milestone), ['status' => 'nope'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_deletes_a_milestone(): void
    {
        [$user, $site] = $this->userWithSite();
        $milestone = SiteMilestone::factory()->forSite($site)->create();
        Sanctum::actingAs($user, ['*']);

        $this->deleteJson(route('api.milestones.destroy', $milestone))->assertNoContent();

        $this->assertDatabaseMissing('site_milestones', ['id' => $milestone->id]);
    }

    public function test_impact_is_null_until_measured_then_exposes_the_measure(): void
    {
        [$user, $site] = $this->userWithSite();
        $pending = SiteMilestone::factory()->forSite($site)->create(['occurred_on' => '2026-10-01', 'title' => 'pending']);
        $measured = SiteMilestone::factory()->forSite($site)->create(['occurred_on' => '2026-10-02', 'title' => 'measured']);
        $measured->forceFill([
            'impact_metric' => 'clicks',
            'impact_before' => 280,
            'impact_after' => 420,
            'impact_delta_pct' => 50,
            'impact_verdict' => 'clear',
            'impact_computed_at' => '2026-11-11 04:30:00',
        ])->save();
        Sanctum::actingAs($user, ['*']);

        $data = collect($this->getJson(route('api.sites.milestones.index', $site))->assertOk()->json('data'))->keyBy('title');

        $this->assertNull($data['pending']['impact']);
        // JSON carries a whole float as 280, so compare loosely.
        $this->assertEquals(
            ['metric' => 'clicks', 'before' => 280.0, 'after' => 420.0, 'delta_pct' => 50.0, 'verdict' => 'clear', 'computed_at' => '2026-11-11T04:30:00+00:00'],
            $data['measured']['impact'],
        );
        $this->assertNull($pending->fresh()->impact_verdict);
    }

    public function test_impact_cannot_be_written_through_the_api(): void
    {
        [$user, $site] = $this->userWithSite();
        $impact = [
            'impact_metric' => 'clicks', 'impact_before' => 1, 'impact_after' => 2,
            'impact_delta_pct' => 100, 'impact_verdict' => 'clear', 'impact_computed_at' => '2026-11-11 04:30:00',
            'impact' => ['verdict' => 'clear'],
        ];
        Sanctum::actingAs($user, ['*']);

        $created = $this->postJson(route('api.sites.milestones.store', $site), $this->payload($impact))->assertCreated();
        $milestone = SiteMilestone::findOrFail($created->json('data.id'));

        $this->patchJson(route('api.milestones.update', $milestone), ['title' => 'renamed'] + $impact)->assertOk();
        $this->postJson(route('api.sites.milestones.batch', $site), ['milestones' => [$this->payload(['import_key' => 'k1'] + $impact)]])->assertOk();

        foreach (SiteMilestone::all() as $row) {
            $this->assertNull($row->impact_metric);
            $this->assertNull($row->impact_verdict);
            $this->assertNull($row->impact_computed_at);
        }
        $this->assertNull($created->json('data.impact'));
    }

    public function test_another_teams_site_and_milestones_are_not_reachable(): void
    {
        [$user] = $this->userWithSite();
        $foreignSite = Site::factory()->create();
        $foreign = SiteMilestone::factory()->forSite($foreignSite)->create();
        Sanctum::actingAs($user, ['*']);

        $this->getJson(route('api.sites.milestones.index', $foreignSite))->assertNotFound();
        $this->postJson(route('api.sites.milestones.store', $foreignSite), $this->payload())->assertNotFound();
        $this->postJson(route('api.sites.milestones.batch', $foreignSite), ['milestones' => [$this->payload()]])->assertNotFound();
        $this->patchJson(route('api.milestones.update', $foreign), ['title' => 'x'])->assertNotFound();
        $this->deleteJson(route('api.milestones.destroy', $foreign))->assertNotFound();

        $this->assertDatabaseHas('site_milestones', ['id' => $foreign->id, 'title' => $foreign->title]);
    }
}
