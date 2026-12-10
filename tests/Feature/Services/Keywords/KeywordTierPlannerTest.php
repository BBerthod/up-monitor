<?php

namespace Tests\Feature\Services\Keywords;

use App\Models\Site;
use App\Models\SiteSeoBrief;
use App\Models\TrackedKeyword;
use App\Models\TrackedKeywordDaily;
use App\Services\Keywords\KeywordTierPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KeywordTierPlannerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    public function test_caps_daily_and_weekly_tiers_including_daily_slots(): void
    {
        $site = Site::factory()->create();
        TrackedKeyword::factory()->for($site)->count(120)->create(['gsc_impressions_28d' => 1, 'tier' => 'monthly']);

        $this->assertSame(['daily' => 10, 'weekly' => 90, 'monthly' => 20, 'changes' => 100], app(KeywordTierPlanner::class)->plan($site));
        $this->assertSame(['daily' => 10, 'monthly' => 20, 'weekly' => 90], $site->trackedKeywords()
            ->selectRaw('tier, COUNT(*) AS total')->groupBy('tier')->orderBy('tier')->pluck('total', 'tier')->map(fn ($count) => (int) $count)->all());
    }

    public function test_eligibility_and_targets_control_tiers(): void
    {
        $site = Site::factory()->create();
        $recent = TrackedKeyword::factory()->for($site)->create(['last_seen_top20_at' => now()->subWeeks(8)->addSecond()]);
        $boundary = TrackedKeyword::factory()->for($site)->create(['last_seen_top20_at' => now()->subWeeks(8)]);
        $stale = TrackedKeyword::factory()->for($site)->create(['last_seen_top20_at' => now()->subWeeks(9)]);
        $target = TrackedKeyword::factory()->for($site)->create(['is_target' => true]);
        $impressions = TrackedKeyword::factory()->for($site)->create(['gsc_impressions_28d' => 1]);
        app(KeywordTierPlanner::class)->plan($site);

        $this->assertSame('daily', $recent->fresh()->tier);
        $this->assertSame('daily', $impressions->fresh()->tier);
        $this->assertSame('monthly', $boundary->fresh()->tier);
        $this->assertSame('monthly', $stale->fresh()->tier);
        $this->assertSame('weekly', $target->fresh()->tier);
    }

    public function test_priority_is_revenue_then_target_then_impressions_then_position_then_id(): void
    {
        config(['monitoring.keyword_serp.daily_slots_per_site' => 1]);
        $site = Site::factory()->create();
        $base = ['tier' => 'monthly', 'gsc_impressions_28d' => 1];
        $stable = TrackedKeyword::factory()->for($site)->create($base);
        $tied = TrackedKeyword::factory()->for($site)->create($base);
        $position = TrackedKeyword::factory()->for($site)->create($base + ['last_position' => 4]);
        $impressions = TrackedKeyword::factory()->for($site)->create(array_replace($base, ['gsc_impressions_28d' => 100]));
        $target = TrackedKeyword::factory()->for($site)->create($base + ['is_target' => true]);
        $revenue = TrackedKeyword::factory()->for($site)->create($base + ['monthly_revenue' => 1]);

        foreach ([$revenue, $target, $impressions, $position, $stable, $tied] as $winner) {
            app(KeywordTierPlanner::class)->plan($site);
            $this->assertSame('daily', $winner->fresh()->tier);
            $winner->update(['active' => false]);
        }
    }

    public function test_paused_inactive_and_unchanged_keywords_are_never_written(): void
    {
        $site = Site::factory()->create();
        $paused = TrackedKeyword::factory()->for($site)->create(['tier' => 'paused', 'gsc_impressions_28d' => 100]);
        $inactive = TrackedKeyword::factory()->for($site)->create(['active' => false, 'gsc_impressions_28d' => 100]);
        $unchanged = TrackedKeyword::factory()->for($site)->create([
            'tier' => 'monthly', 'next_check_at' => now()->addDays(3), 'tier_changed_at' => now()->subDay(),
        ]);
        $before = [$paused->fresh()->getAttributes(), $inactive->fresh()->getAttributes(), $unchanged->fresh()->getAttributes()];
        $this->travel(1)->days();

        $this->assertSame(0, app(KeywordTierPlanner::class)->plan($site)['changes']);
        foreach ([$paused, $inactive, $unchanged] as $index => $keyword) {
            $this->assertSame($before[$index], $keyword->fresh()->getAttributes());
        }
    }

    public function test_changed_tiers_recalculate_due_dates_and_first_checks_are_due_now(): void
    {
        $site = Site::factory()->create();
        $daily = TrackedKeyword::factory()->for($site)->create(['last_checked_at' => now()->subDays(5), 'gsc_impressions_28d' => 1]);
        $weekly = TrackedKeyword::factory()->for($site)->create(['tier' => 'monthly', 'is_target' => true, 'last_checked_at' => now()->subDays(2)]);
        $monthly = TrackedKeyword::factory()->for($site)->create(['last_checked_at' => now()->subDays(2)]);
        $first = TrackedKeyword::factory()->for($site)->create();
        app(KeywordTierPlanner::class)->plan($site);

        foreach ([[$daily, -4], [$weekly, 5], [$monthly, 28], [$first, 0]] as [$keyword, $days]) {
            $fresh = $keyword->fresh();
            $this->assertTrue($fresh->next_check_at->equalTo(now()->addDays($days)));
            $this->assertTrue($fresh->tier_changed_at->equalTo(now()));
        }
        $updatedAt = $daily->fresh()->updated_at;
        $this->travel(1)->days();
        app(KeywordTierPlanner::class)->plan($site);
        $this->assertTrue($daily->fresh()->updated_at->equalTo($updatedAt));
        $this->assertTrue($daily->fresh()->next_check_at->equalTo($daily->fresh()->last_checked_at->addDay()));
    }

    public function test_targets_do_not_displace_reserved_daily_slots(): void
    {
        config(['monitoring.keyword_serp.weekly_cap_per_site' => 2, 'monitoring.keyword_serp.daily_slots_per_site' => 1]);
        $site = Site::factory()->create();
        TrackedKeyword::factory()->for($site)->count(3)->create(['is_target' => true]);
        $eligible = TrackedKeyword::factory()->for($site)->create(['gsc_impressions_28d' => 1]);
        $this->assertSame(['daily' => 1, 'weekly' => 1, 'monthly' => 2, 'changes' => 3], app(KeywordTierPlanner::class)->plan($site));
        $this->assertSame('daily', $eligible->fresh()->tier);
    }

    public function test_locked_keywords_are_never_modified_and_a_locked_daily_keyword_takes_a_slot(): void
    {
        config(['monitoring.keyword_serp.daily_slots_per_site' => 2]);
        $site = Site::factory()->create();
        $lockedDaily = TrackedKeyword::factory()->for($site)->create(['tier' => 'daily', 'tier_locked' => true]);
        $lockedMonthly = TrackedKeyword::factory()->for($site)->create(['tier' => 'monthly', 'tier_locked' => true, 'gsc_impressions_28d' => 500, 'is_target' => true]);
        $first = TrackedKeyword::factory()->for($site)->create(['tier' => 'monthly', 'gsc_impressions_28d' => 9]);
        $second = TrackedKeyword::factory()->for($site)->create(['tier' => 'monthly', 'gsc_impressions_28d' => 8]);
        $before = [$lockedDaily->fresh()->getAttributes(), $lockedMonthly->fresh()->getAttributes()];
        $this->travel(1)->days();

        $counts = app(KeywordTierPlanner::class)->plan($site);

        $this->assertSame(['daily' => 2, 'weekly' => 1, 'monthly' => 1, 'changes' => 2], $counts);
        $this->assertSame($before, [$lockedDaily->fresh()->getAttributes(), $lockedMonthly->fresh()->getAttributes()]);
        $this->assertSame('daily', $first->fresh()->tier);
        $this->assertSame('weekly', $second->fresh()->tier);
    }

    public function test_daily_requires_a_known_position_inside_the_window(): void
    {
        $site = Site::factory()->create();
        $make = fn (array $attributes) => TrackedKeyword::factory()->for($site)->create($attributes + ['tier' => 'monthly', 'gsc_impressions_28d' => 1]);
        $brand = $make(['last_position' => 1]);
        $top2 = $make(['last_position' => 2]);
        $edgeLow = $make(['last_position' => 3]);
        $edgeHigh = $make(['last_position' => 30]);
        $far = $make(['last_position' => 31]);
        $unknown = $make([]);
        $gscIn = $make([]);
        $gscOut = $make([]);
        TrackedKeywordDaily::factory()->for($gscIn)->create(['day' => today()->subDays(3), 'position' => 12]);
        TrackedKeywordDaily::factory()->for($gscOut)->create(['day' => today()->subDays(3), 'position' => 1]);
        TrackedKeywordDaily::factory()->for($gscOut)->create(['day' => today()->subDays(9), 'position' => 12]);
        $gscOverLast = $make(['last_position' => 40]);
        TrackedKeywordDaily::factory()->for($gscOverLast)->create(['day' => today()->subDay(), 'position' => 10]);
        $lastOverGsc = $make(['last_position' => 5]);
        TrackedKeywordDaily::factory()->for($lastOverGsc)->create(['day' => today()->subDay(), 'position' => 45]);

        app(KeywordTierPlanner::class)->plan($site);

        foreach ([$edgeLow, $edgeHigh, $unknown, $gscIn, $gscOverLast] as $keyword) {
            $this->assertSame('daily', $keyword->fresh()->tier);
        }
        foreach ([$brand, $top2, $far, $gscOut, $lastOverGsc] as $keyword) {
            $this->assertSame('weekly', $keyword->fresh()->tier);
        }
    }

    public function test_the_position_window_is_configurable_and_does_not_apply_to_weekly(): void
    {
        config(['monitoring.keyword_serp.daily_position_window' => [1, 5]]);
        $site = Site::factory()->create();
        $brand = TrackedKeyword::factory()->for($site)->create(['tier' => 'monthly', 'gsc_impressions_28d' => 1, 'last_position' => 1]);
        $far = TrackedKeyword::factory()->for($site)->create(['tier' => 'monthly', 'gsc_impressions_28d' => 1, 'last_position' => 20]);

        app(KeywordTierPlanner::class)->plan($site);

        $this->assertSame('daily', $brand->fresh()->tier);
        $this->assertSame('weekly', $far->fresh()->tier);
    }

    public function test_brand_keywords_keep_two_weekly_checks_and_the_rest_are_paused(): void
    {
        $site = Site::factory()->create();
        SiteSeoBrief::factory()->for($site)->create(['brand_terms' => ['Acme Énigmes', 'ab']]);
        $make = fn (string $keyword, array $attributes = []) => TrackedKeyword::factory()->for($site)->create($attributes + [
            'keyword' => $keyword, 'tier' => 'monthly', 'gsc_impressions_28d' => 1,
        ]);
        $top = $make('acme énigmes avis', ['gsc_impressions_28d' => 90]);
        $second = $make('acme-énigmes', ['gsc_impressions_28d' => 50]);
        $third = $make('prix acme énigmes', ['gsc_impressions_28d' => 50]);
        $tiny = $make('ab test', ['gsc_impressions_28d' => 70]);
        $partial = $make('acme énigmesx', ['gsc_impressions_28d' => 70]);
        $target = $make('acme énigmes boutique', ['is_target' => true, 'gsc_impressions_28d' => 5]);
        $locked = $make('acme énigmes forum', ['tier' => 'daily', 'tier_locked' => true]);
        $other = $make('escape game');

        $counts = app(KeywordTierPlanner::class)->plan($site);

        $this->assertSame('weekly', $top->fresh()->tier);
        $this->assertSame('weekly', $second->fresh()->tier);
        $this->assertSame('paused', $third->fresh()->tier);
        $this->assertSame('daily', $tiny->fresh()->tier);
        $this->assertSame('daily', $partial->fresh()->tier);
        $this->assertSame('daily', $target->fresh()->tier);
        $this->assertSame('daily', $locked->fresh()->tier);
        $this->assertSame('daily', $other->fresh()->tier);
        $this->assertSame(['daily' => 5, 'weekly' => 2, 'monthly' => 0], array_intersect_key($counts, array_flip(['daily', 'weekly', 'monthly'])));
    }

    public function test_a_paused_brand_keyword_that_overtakes_a_weekly_one_is_revisited(): void
    {
        $site = Site::factory()->create();
        SiteSeoBrief::factory()->for($site)->create(['brand_terms' => ['acme']]);
        $make = fn (string $keyword, string $tier, int $impressions, array $attributes = []) => TrackedKeyword::factory()->for($site)->create($attributes + [
            'keyword' => $keyword, 'tier' => $tier, 'gsc_impressions_28d' => $impressions,
        ]);
        $top = $make('acme avis', 'weekly', 90);
        $weak = $make('acme prix', 'weekly', 10);
        $risen = $make('acme forum', 'paused', 50, ['last_checked_at' => now()->subDays(2)]);

        $counts = app(KeywordTierPlanner::class)->plan($site);

        $this->assertSame('weekly', $top->fresh()->tier);
        $this->assertSame('weekly', $risen->fresh()->tier);
        $this->assertTrue($risen->fresh()->next_check_at->equalTo(now()->addDays(5)));
        $this->assertSame('paused', $weak->fresh()->tier);
        $this->assertSame(['daily' => 0, 'weekly' => 2, 'monthly' => 0, 'changes' => 2], $counts);
    }

    public function test_a_locked_brand_pause_stays_paused_despite_strong_impressions(): void
    {
        $site = Site::factory()->create();
        SiteSeoBrief::factory()->for($site)->create(['brand_terms' => ['acme']]);
        $locked = TrackedKeyword::factory()->for($site)->create(['keyword' => 'acme avis', 'tier' => 'paused', 'tier_locked' => true, 'gsc_impressions_28d' => 500]);
        $before = $locked->fresh()->getAttributes();
        $this->travel(1)->days();

        $counts = app(KeywordTierPlanner::class)->plan($site);

        $this->assertSame($before, $locked->fresh()->getAttributes());
        $this->assertSame(['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'changes' => 0], $counts);
    }

    public function test_an_unlocked_non_brand_pause_is_left_alone_and_not_counted(): void
    {
        $site = Site::factory()->create();
        SiteSeoBrief::factory()->for($site)->create(['brand_terms' => ['acme']]);
        $clustered = TrackedKeyword::factory()->for($site)->create(['keyword' => 'escape game', 'tier' => 'paused', 'gsc_impressions_28d' => 500]);
        $before = $clustered->fresh()->getAttributes();
        $this->travel(1)->days();

        $counts = app(KeywordTierPlanner::class)->plan($site);

        $this->assertSame($before, $clustered->fresh()->getAttributes());
        $this->assertSame(['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'changes' => 0], $counts);
    }

    public function test_a_brand_pause_outside_the_top_two_is_not_rewritten(): void
    {
        $site = Site::factory()->create();
        SiteSeoBrief::factory()->for($site)->create(['brand_terms' => ['acme']]);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'acme avis', 'tier' => 'weekly', 'gsc_impressions_28d' => 90]);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'acme prix', 'tier' => 'weekly', 'gsc_impressions_28d' => 80]);
        $paused = TrackedKeyword::factory()->for($site)->create([
            'keyword' => 'acme forum', 'tier' => 'paused', 'gsc_impressions_28d' => 5, 'tier_changed_at' => now()->subDay(),
        ]);
        $before = $paused->fresh()->getAttributes();
        $this->travel(1)->days();

        $this->assertSame(0, app(KeywordTierPlanner::class)->plan($site)['changes']);
        $this->assertSame($before, $paused->fresh()->getAttributes());
    }

    public function test_brand_limit_is_configurable_and_never_makes_a_brand_keyword_daily(): void
    {
        config(['monitoring.keyword_serp.brand_weekly_max' => 0]);
        $site = Site::factory()->create();
        SiteSeoBrief::factory()->for($site)->create(['brand_terms' => ['acme']]);
        $brand = TrackedKeyword::factory()->for($site)->create(['keyword' => 'acme', 'tier' => 'daily', 'gsc_impressions_28d' => 100]);

        app(KeywordTierPlanner::class)->plan($site);

        $this->assertSame('paused', $brand->fresh()->tier);
    }

    public function test_without_brief_or_brand_terms_nothing_changes(): void
    {
        $site = Site::factory()->create();
        $first = TrackedKeyword::factory()->for($site)->create(['keyword' => 'acme', 'tier' => 'monthly', 'gsc_impressions_28d' => 1]);
        app(KeywordTierPlanner::class)->plan($site);
        $this->assertSame('daily', $first->fresh()->tier);

        SiteSeoBrief::factory()->for($site)->create(['brand_terms' => null]);
        $first->update(['tier' => 'monthly']);
        app(KeywordTierPlanner::class)->plan($site);
        $this->assertSame('daily', $first->fresh()->tier);
    }
}
