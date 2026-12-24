<?php

namespace Tests\Feature\Services;

use App\Enums\RecommendationKind;
use App\Enums\RecommendationLevel;
use App\Enums\RecommendationStatus;
use App\Models\Site;
use App\Models\SiteRecommendation;
use App\Models\Team;
use App\Services\SiteRecommendationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SiteRecommendationServiceTest extends TestCase
{
    use RefreshDatabase;

    private SiteRecommendationService $service;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new SiteRecommendationService;
        $this->site = Site::factory()->create(['alias' => 'alpha']);
    }

    private function item(array $overrides = []): array
    {
        return array_merge(['kind' => 'problem', 'title' => 'Thin category pages'], $overrides);
    }

    public function test_measuring_is_active_in_sync_scope_and_week_summary(): void
    {
        $row = SiteRecommendation::factory()->forSite($this->site)->create(['status' => 'measuring', 'last_seen_on' => now()->toDateString()]);
        $counts = $this->service->sync($this->site, [$this->item(['kind' => $row->kind->value, 'title' => $row->title])], 'run', now());
        $this->assertSame(['created' => 0, 'updated' => 1, 'kept_closed' => 0], $counts);
        $this->assertSame(1, SiteRecommendation::withoutGlobalScopes()->open()->count());
        $summary = $this->service->weekSummary($this->site->team_id);
        $this->assertContains($row->id, array_column($summary['sites'][0]['recommendations'], 'id'));
    }

    public function test_normalizes_case_accents_and_punctuation(): void
    {
        $this->assertSame('ameliorer l ecriture des titres 2026', SiteRecommendationService::normalizeTitle("  Améliorer l'écriture des TITRES — 2026 !! "));
        $this->assertSame(
            SiteRecommendationService::normalizeTitle('Fix: the "Title" tags.'),
            SiteRecommendationService::normalizeTitle('fix the title   tags'),
        );
        $this->assertSame('', SiteRecommendationService::normalizeTitle('?!...'));
        $this->assertSame(255, strlen(SiteRecommendationService::normalizeTitle(str_repeat('a', 400))));
    }

    public function test_creates_new_recommendations_open(): void
    {
        $result = $this->service->sync($this->site, [
            $this->item(['facet' => 'content', 'detail' => 'd', 'evidence' => 'e', 'impact' => 'high', 'effort' => 'low']),
            $this->item(['kind' => 'action', 'title' => 'Add internal links']),
        ], 'run-1', Carbon::parse('2026-11-09'));

        $this->assertSame(['created' => 2, 'updated' => 0, 'kept_closed' => 0], $result);

        $row = SiteRecommendation::withoutGlobalScopes()->where('kind', 'problem')->firstOrFail();
        $this->assertSame($this->site->team_id, $row->team_id);
        $this->assertSame(RecommendationStatus::OPEN, $row->status);
        $this->assertSame('2026-11-09', $row->first_seen_on->toDateString());
        $this->assertSame('2026-11-09', $row->last_seen_on->toDateString());
        $this->assertSame('run-1', $row->source_run_id);
        $this->assertSame('thin category pages', $row->title_key);
        $this->assertSame(RecommendationLevel::HIGH, $row->impact);
    }

    public function test_update_keeps_status_and_first_seen(): void
    {
        $this->service->sync($this->site, [$this->item(['impact' => 'low'])], 'run-1', Carbon::parse('2026-11-02'));
        $row = SiteRecommendation::withoutGlobalScopes()->firstOrFail();
        $this->service->setStatus($row, RecommendationStatus::DONE);

        $result = $this->service->sync($this->site, [
            $this->item(['title' => 'thin category pages!', 'impact' => 'high', 'detail' => 'new']),
        ], 'run-2', Carbon::parse('2026-11-09'));

        $this->assertSame(['created' => 0, 'updated' => 0, 'kept_closed' => 1], $result);
        $row->refresh();
        $this->assertSame(RecommendationStatus::DONE, $row->status);
        $this->assertSame('2026-11-02', $row->first_seen_on->toDateString());
        $this->assertSame('2026-11-09', $row->last_seen_on->toDateString());
        $this->assertSame('thin category pages!', $row->title);
        $this->assertSame(RecommendationLevel::HIGH, $row->impact);
        $this->assertSame('new', $row->detail);
        $this->assertSame('run-2', $row->source_run_id);
    }

    public function test_done_recommendation_is_not_duplicated_by_the_next_run(): void
    {
        $this->service->sync($this->site, [$this->item()], 'run-1', Carbon::parse('2026-11-02'));
        $this->service->setStatus(SiteRecommendation::withoutGlobalScopes()->firstOrFail(), RecommendationStatus::DONE);

        $this->service->sync($this->site, [$this->item(['title' => 'THIN category   pages'])], 'run-2', Carbon::parse('2026-11-09'));

        $this->assertSame(1, SiteRecommendation::withoutGlobalScopes()->count());
        $this->assertSame(0, SiteRecommendation::withoutGlobalScopes()->open()->count());
        $this->assertSame(RecommendationStatus::DONE, SiteRecommendation::withoutGlobalScopes()->firstOrFail()->status);
    }

    public function test_dismissed_stays_dismissed(): void
    {
        $this->service->sync($this->site, [$this->item()], 'run-1', Carbon::parse('2026-11-02'));
        $this->service->setStatus(SiteRecommendation::withoutGlobalScopes()->firstOrFail(), RecommendationStatus::DISMISSED);

        $this->service->sync($this->site, [$this->item()], 'run-2', Carbon::parse('2026-11-09'));

        $this->assertSame(RecommendationStatus::DISMISSED, SiteRecommendation::withoutGlobalScopes()->firstOrFail()->status);
    }

    public function test_open_known_recommendation_counts_as_updated(): void
    {
        $this->service->sync($this->site, [$this->item()], 'run-1', Carbon::parse('2026-11-02'));

        $result = $this->service->sync($this->site, [$this->item()], 'run-2', Carbon::parse('2026-11-09'));

        $this->assertSame(['created' => 0, 'updated' => 1, 'kept_closed' => 0], $result);
    }

    public function test_same_title_with_another_kind_is_a_distinct_recommendation(): void
    {
        $this->service->sync($this->site, [$this->item(), $this->item(['kind' => 'action'])], 'run-1', now());

        $this->assertSame(2, SiteRecommendation::withoutGlobalScopes()->count());
    }

    public function test_duplicate_in_a_batch_keeps_the_last_and_counts_once(): void
    {
        $result = $this->service->sync($this->site, [
            $this->item(['detail' => 'first']),
            $this->item(['title' => 'THIN CATEGORY PAGES.', 'detail' => 'last']),
        ], 'run-1', now());

        $this->assertSame(['created' => 1, 'updated' => 0, 'kept_closed' => 0], $result);
        $this->assertSame('last', SiteRecommendation::withoutGlobalScopes()->firstOrFail()->detail);
    }

    public function test_last_seen_never_moves_backwards(): void
    {
        $this->service->sync($this->site, [$this->item()], 'run-2', Carbon::parse('2026-11-09'));
        $this->service->sync($this->site, [$this->item()], 'run-1', Carbon::parse('2026-11-02'));

        $row = SiteRecommendation::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('2026-11-09', $row->last_seen_on->toDateString());
        $this->assertSame('2026-11-09', $row->first_seen_on->toDateString());
    }

    public function test_items_without_a_key_are_skipped(): void
    {
        $result = $this->service->sync($this->site, [$this->item(['title' => '!!!'])], 'run-1', now());

        $this->assertSame(['created' => 0, 'updated' => 0, 'kept_closed' => 0], $result);
    }

    public function test_set_status_stamps_the_change_only_when_it_changes(): void
    {
        $row = SiteRecommendation::factory()->forSite($this->site)->create();

        $this->service->setStatus($row, RecommendationStatus::OPEN);
        $this->assertNull($row->fresh()->status_changed_at);

        $this->service->setStatus($row, RecommendationStatus::DONE);
        $stamp = $row->fresh()->status_changed_at;
        $this->assertNotNull($stamp);

        $this->travel(1)->hours();
        $this->service->setStatus($row, RecommendationStatus::DONE);
        $this->assertEquals($stamp, $row->fresh()->status_changed_at);
    }

    public function test_ranked_orders_by_impact_then_effort_then_recency_then_id(): void
    {
        $make = fn (string $title, ?RecommendationLevel $impact, ?RecommendationLevel $effort, string $seen = '2026-11-09') => SiteRecommendation::factory()
            ->forSite($this->site)->impact($impact)->effort($effort)->seenOn($seen)->create(['title' => $title]);

        $make('null-impact', null, RecommendationLevel::LOW);
        $make('low-impact', RecommendationLevel::LOW, RecommendationLevel::LOW);
        $make('medium-costly', RecommendationLevel::MEDIUM, RecommendationLevel::HIGH);
        $make('medium-cheap-old', RecommendationLevel::MEDIUM, RecommendationLevel::LOW, '2026-11-01');
        $make('medium-cheap-new', RecommendationLevel::MEDIUM, RecommendationLevel::LOW, '2026-11-08');
        $make('high-no-effort', RecommendationLevel::HIGH, null);
        $make('high-costly', RecommendationLevel::HIGH, RecommendationLevel::HIGH);
        $make('high-cheap-a', RecommendationLevel::HIGH, RecommendationLevel::LOW);
        $make('high-cheap-b', RecommendationLevel::HIGH, RecommendationLevel::LOW);

        $this->assertSame(
            ['high-cheap-a', 'high-cheap-b', 'high-costly', 'high-no-effort', 'medium-cheap-new', 'medium-cheap-old', 'medium-costly', 'low-impact', 'null-impact'],
            SiteRecommendation::withoutGlobalScopes()->ranked()->pluck('title')->all(),
        );
    }

    public function test_week_summary_window_is_eight_days_and_open_only(): void
    {
        $today = Carbon::parse('2026-11-10');
        $make = fn (string $title, string $seen, array $state = []) => SiteRecommendation::factory()->forSite($this->site)->seenOn($seen)->create(['title' => $title] + $state);

        $make('today', '2026-11-10');
        $make('edge', '2026-11-03');
        $make('too old', '2026-11-02');
        $make('closed', '2026-11-09', ['status' => 'done', 'status_changed_at' => $today->copy()->subDays(2)]);
        $make('dismissed', '2026-11-09', ['status' => 'dismissed']);

        $summary = $this->service->weekSummary($this->site->team_id, $today);

        $this->assertEqualsCanonicalizing(['today', 'edge'], array_column($summary['problems'], 'title'));
        $this->assertSame(2, $summary['counts']['open_problems']);
        $this->assertSame(1, $summary['counts']['done_last_7_days']);
    }

    public function test_week_summary_excludes_paused_sites_and_other_teams(): void
    {
        $paused = Site::factory()->create(['team_id' => $this->site->team_id, 'tracking_status' => 'paused']);
        SiteRecommendation::factory()->forSite($paused)->create(['title' => 'paused one']);
        SiteRecommendation::factory()->forSite($this->site)->create(['title' => 'tracked one']);
        SiteRecommendation::factory()->create(['title' => 'foreign']);

        $summary = $this->service->weekSummary(Team::findOrFail($this->site->team_id));

        $this->assertSame(['tracked one'], array_column($summary['problems'], 'title'));
        $this->assertSame([$this->site->id], array_column($summary['sites'], 'id'));
        $this->assertSame(1, $summary['counts']['open_problems']);
    }

    public function test_week_summary_caps_lists_at_five_and_counts_every_kind(): void
    {
        SiteRecommendation::factory()->count(7)->forSite($this->site)->create();
        SiteRecommendation::factory()->count(6)->forSite($this->site)->kind(RecommendationKind::ACTION)->create();
        SiteRecommendation::factory()->count(2)->forSite($this->site)->kind(RecommendationKind::OPPORTUNITY)->create();

        $summary = $this->service->weekSummary($this->site->team_id);

        $this->assertCount(5, $summary['problems']);
        $this->assertCount(5, $summary['actions']);
        $this->assertSame(
            ['open_problems' => 7, 'open_actions' => 6, 'open_opportunities' => 2, 'done_last_7_days' => 0],
            $summary['counts'],
        );
        $this->assertCount(1, $summary['sites']);
        $this->assertSame(
            ['id' => $this->site->id, 'name' => 'alpha', 'problems' => 7, 'actions' => 6, 'opportunities' => 2],
            array_diff_key($summary['sites'][0], ['recommendations' => 0]),
        );
        $this->assertCount(15, $summary['sites'][0]['recommendations']);
        $this->assertSame('alpha', $summary['problems'][0]['site_alias']);
    }

    public function test_week_summary_lists_every_open_recommendation_under_its_site(): void
    {
        $today = Carbon::parse('2026-11-10');
        $make = fn (Site $site, string $title, RecommendationKind $kind, string $seen = '2026-11-10', array $state = []) => SiteRecommendation::factory()
            ->forSite($site)->kind($kind)->seenOn($seen)->create(['title' => $title] + $state);

        $other = Site::factory()->create(['team_id' => $this->site->team_id, 'alias' => 'beta']);
        $paused = Site::factory()->create(['team_id' => $this->site->team_id, 'tracking_status' => 'paused']);

        $make($this->site, 'opp', RecommendationKind::OPPORTUNITY);
        $make($this->site, 'act', RecommendationKind::ACTION);
        $make($this->site, 'prob-b', RecommendationKind::PROBLEM);
        $make($this->site, 'prob-a', RecommendationKind::PROBLEM, '2026-11-09');
        $make($this->site, 'edge', RecommendationKind::ACTION, '2026-11-03');
        $make($this->site, 'too old', RecommendationKind::PROBLEM, '2026-11-02');
        $make($this->site, 'done', RecommendationKind::PROBLEM, '2026-11-10', ['status' => 'done', 'status_changed_at' => $today]);
        $make($this->site, 'dismissed', RecommendationKind::OPPORTUNITY, '2026-11-10', ['status' => 'dismissed']);
        $make($other, 'beta opp', RecommendationKind::OPPORTUNITY);
        $make($paused, 'paused one', RecommendationKind::PROBLEM);
        SiteRecommendation::factory()->create(['title' => 'foreign']);

        $summary = $this->service->weekSummary($this->site->team_id, $today);
        $bySite = array_column($summary['sites'], 'recommendations', 'id');

        $this->assertSame([$this->site->id, $other->id], array_column($summary['sites'], 'id'));
        $this->assertSame(['prob-b', 'prob-a', 'act', 'edge', 'opp'], array_column($bySite[$this->site->id], 'title'));
        $this->assertSame(['beta opp'], array_column($bySite[$other->id], 'title'));
        $this->assertSame('alpha', $bySite[$this->site->id][0]['site_alias']);
    }

    public function test_week_summary_last_run_and_empty_case(): void
    {
        $empty = $this->service->weekSummary($this->site->team_id);
        $this->assertNull($empty['last_run']);
        $this->assertSame([], $empty['problems']);
        $this->assertSame([], $empty['sites']);

        SiteRecommendation::factory()->forSite($this->site)->seenOn('2026-11-02')->create(['source_run_id' => 'run-old']);
        SiteRecommendation::factory()->forSite($this->site)->seenOn('2026-11-09')->create(['source_run_id' => 'run-new']);

        $this->assertSame(
            ['run_id' => 'run-new', 'seen_on' => '2026-11-09'],
            $this->service->weekSummary($this->site->team_id, Carbon::parse('2026-11-10'))['last_run'],
        );
    }

    public function test_week_summary_does_not_run_a_query_per_recommendation(): void
    {
        SiteRecommendation::factory()->count(5)->forSite($this->site)->create();
        $other = Site::factory()->create(['team_id' => $this->site->team_id]);
        SiteRecommendation::factory()->count(5)->forSite($other)->create();

        \DB::enableQueryLog();
        $this->service->weekSummary($this->site->team_id);

        $this->assertLessThanOrEqual(9, count(\DB::getQueryLog()));
    }
}
