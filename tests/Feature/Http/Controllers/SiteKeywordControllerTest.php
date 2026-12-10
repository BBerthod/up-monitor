<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\SerpSnapshot;
use App\Models\SerpTask;
use App\Models\Site;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Models\TrackedKeywordDaily;
use App\Models\UrlBacklinkSnapshot;
use App\Models\UrlCruxSnapshot;
use App\Models\UrlIndexState;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

class SiteKeywordControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    /** @return array{User, Site} */
    private function context(): array
    {
        $team = Team::factory()->create();

        return [User::factory()->create(['team_id' => $team->id]), Site::factory()->for($team)->create()];
    }

    public function test_a_human_tier_change_locks_the_tier_in_both_directions(): void
    {
        [$user, $site] = $this->context();
        $keyword = TrackedKeyword::factory()->for($site)->create(['tier' => 'daily']);
        $url = route('sites.keywords.update', [$site, $keyword]);
        $this->assertFalse($keyword->fresh()->tier_locked);

        $this->actingAs($user)->patch($url, ['tier' => 'paused'])->assertRedirect();
        $this->assertTrue($keyword->fresh()->tier_locked);

        $keyword->update(['tier_locked' => false]);
        $this->patch($url, ['tier' => 'weekly'])->assertRedirect();
        $this->assertTrue($keyword->fresh()->tier_locked);
    }

    public function test_page_props_gsc_window_latest_snapshot_and_latest_url_state(): void
    {
        [$user, $site] = $this->context();
        $url = 'https://example.com/page';
        $keyword = TrackedKeyword::factory()->for($site)->create(['target_url' => $url, 'last_position' => 3]);
        foreach ([1 => 2, 7 => 6, 8 => 99, 0 => 99] as $days => $position) {
            TrackedKeywordDaily::factory()->for($keyword)->create(['day' => today()->subDays($days), 'position' => $position]);
        }
        SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDay(), 'our_url' => $url]);
        $latest = SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now(), 'our_url' => null, 'depth' => 10]);
        UrlIndexState::factory()->for($site)->create(['url' => $url, 'verdict' => 'FAIL', 'inspected_at' => now()->subDay()]);
        UrlIndexState::factory()->for($site)->create(['url' => $url, 'verdict' => 'PASS', 'inspected_at' => now()]);
        UrlCruxSnapshot::factory()->for($site)->create(['url' => $url, 'has_data' => true, 'lcp_ms' => 1200, 'captured_at' => now()->subDay()]);
        UrlCruxSnapshot::factory()->for($site)->create(['url' => $url, 'has_data' => false, 'captured_at' => now()]);
        UrlBacklinkSnapshot::factory()->for($site)->create(['url' => $url, 'link_count' => 99, 'captured_at' => now()->subDay()]);
        UrlBacklinkSnapshot::factory()->for($site)->create(['url' => $url, 'link_count' => 3, 'captured_at' => now()]);

        $this->actingAs($user)->get(route('sites.keywords', $site))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Sites/Keywords')->where('site.id', $site->id)->where('canUpdate', true)
            ->has('keywords.data', 1)->where('keywords.data.0.latest_snapshot.id', $latest->id)
            ->where('keywords.data.0.latest_snapshot.depth', 10)
            ->where('keywords.data.0.gsc_position', fn ($value) => (float) $value === 4.0)
            ->where('pages.0.index.verdict', 'PASS')->where('pages.0.crux.has_data', false)->where('pages.0.backlinks.link_count', 3)
            ->has('budget')->has('competitors')->has('aiOverviews')->has('markets')->has('filters')->has('googleEnabled'));
    }

    public function test_budget_shows_only_the_team_spending_and_does_not_log(): void
    {
        [$user, $site] = $this->context();
        [, $other] = $this->context();
        SerpTask::factory()->for(TrackedKeyword::factory()->for($site))->create(['cost_usd' => 1.25]);
        SerpTask::factory()->for(TrackedKeyword::factory()->for($other))->create(['cost_usd' => 9]);
        Log::spy();

        $this->actingAs($user)->get(route('sites.keywords', $site))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('budget.spentUsd', 1.25)->where('budget.blocked', false)->where('budget.monthlyUsd', 4));
        Log::shouldNotHaveReceived('info', ['SERP budget decision', Mockery::any()]);
    }

    public function test_filters_and_literal_like_characters(): void
    {
        [$user, $site] = $this->context();
        $match = TrackedKeyword::factory()->for($site)->create(['keyword' => 'gain 50%_! seo', 'market' => 'fr', 'tier' => 'monthly', 'is_target' => true]);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'gain 500xyz seo', 'market' => 'fr', 'tier' => 'monthly', 'is_target' => true]);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'gain 50%_! seo', 'market' => 'en', 'tier' => 'monthly', 'is_target' => true]);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'gain 50%_! seo autre', 'market' => 'fr', 'tier' => 'weekly', 'is_target' => true]);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'gain 50%_! seo encore', 'market' => 'fr', 'tier' => 'monthly', 'is_target' => false]);
        $this->actingAs($user)->get(route('sites.keywords', [$site, 'market' => 'fr', 'tier' => 'monthly', 'targets' => 1, 'search' => '50%_!']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->has('keywords.data', 1)->where('keywords.data.0.id', $match->id));
    }

    public function test_pagination_and_null_positions_last(): void
    {
        [$user, $site] = $this->context();
        $null = TrackedKeyword::factory()->for($site)->create(['last_position' => null]);
        TrackedKeyword::factory()->for($site)->count(50)->create(['last_position' => 20]);
        $first = TrackedKeyword::factory()->for($site)->create(['last_position' => 1]);
        $this->actingAs($user)->get(route('sites.keywords', $site))->assertInertia(fn (Assert $page) => $page
            ->has('keywords.data', 50)->where('keywords.total', 52)->where('keywords.data.0.id', $first->id));
        $this->get(route('sites.keywords', [$site, 'page' => 2]))->assertInertia(fn (Assert $page) => $page
            ->has('keywords.data', 2)->where('keywords.data.1.id', $null->id));
    }

    public function test_other_team_cannot_read_or_write(): void
    {
        [$user] = $this->context();
        [, $other] = $this->context();
        $keyword = TrackedKeyword::factory()->for($other)->create();
        $this->actingAs($user)->get(route('sites.keywords', $other))->assertNotFound();
        $this->patch(route('sites.keywords.update', [$other, $keyword]), ['tier' => 'paused'])->assertNotFound();
    }

    public function test_pause_resume_strict_transitions_and_site_membership(): void
    {
        [$user, $site] = $this->context();
        $keyword = TrackedKeyword::factory()->for($site)->create(['tier' => 'daily']);
        $url = route('sites.keywords.update', [$site, $keyword]);
        $this->actingAs($user)->patch($url, ['tier' => 'weekly'])->assertSessionHasErrors('tier');
        $this->patch($url, ['tier' => 'paused'])->assertRedirect();
        $this->assertSame('paused', $keyword->fresh()->tier);
        $this->patch($url, ['tier' => 'paused'])->assertSessionHasErrors('tier');
        $this->patch($url, ['tier' => 'monthly'])->assertSessionHasErrors('tier');
        $this->patch($url, ['tier' => 'weekly'])->assertRedirect();
        $this->assertSame('weekly', $keyword->fresh()->tier);
        $this->patch($url, ['tier' => 'paused', 'active' => false])->assertSessionHasErrors('active');
        $other = Site::factory()->for($site->team)->create();
        $foreign = TrackedKeyword::factory()->for($other)->create();
        $this->patch(route('sites.keywords.update', [$site, $foreign]), ['tier' => 'paused'])->assertNotFound();
    }

    public function test_update_policy_is_required_to_change_the_tier(): void
    {
        [$user, $site] = $this->context();
        $keyword = TrackedKeyword::factory()->for($site)->create();
        Gate::before(fn (User $user, string $ability): ?bool => $ability === 'update' ? false : null);
        $this->actingAs($user)->patch(route('sites.keywords.update', [$site, $keyword]), ['tier' => 'paused'])->assertForbidden();
    }
}
