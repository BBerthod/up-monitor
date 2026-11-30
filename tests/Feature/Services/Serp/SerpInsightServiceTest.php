<?php

namespace Tests\Feature\Services\Serp;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\SerpResult;
use App\Models\SerpSnapshot;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Services\Serp\SerpInsightService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SerpInsightServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    public function test_groups_and_sorts_target_mismatches_and_tracks_latest_considered_capture(): void
    {
        $site = Site::factory()->create();
        foreach ([['zebra', 4], ['beta', 2], ['alpha', 2]] as [$word, $position]) {
            $keyword = TrackedKeyword::factory()->for($site)->create(['keyword' => $word, 'market' => 'fr', 'target_url' => 'https://example.com/target']);
            SerpSnapshot::factory()->for($keyword)->create([
                'target_matched' => false, 'position' => $position,
                'our_url' => 'https://example.com/other', 'checked_at' => now()->subDay(),
            ]);
        }
        $latest = SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($site))->create(['target_matched' => true]);

        $this->assertSame(1, app(SerpInsightService::class)->detectForSite($site));

        $insight = Insight::withoutGlobalScopes()->sole();
        $this->assertSame(InsightType::KEYWORD_TARGET_MISMATCH, $insight->type);
        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertSame('3 keyword(s) rank with another page than their target — worst: "alpha"', $insight->title);
        $this->assertSame(['alpha', 'beta', 'zebra'], array_column($insight->payload['findings'], 'keyword'));
        $this->assertSame([
            'keyword' => 'alpha', 'market' => 'fr', 'target_url' => 'https://example.com/target',
            'our_url' => 'https://example.com/other', 'position' => 2,
        ], $insight->payload['findings'][0]);
        $this->assertSame($latest->fresh()->checked_at->toIso8601String(), $insight->fresh()->payload['checked_through']);
    }

    public function test_ignores_unknown_matching_stale_inactive_paused_and_superseded_mismatches(): void
    {
        $site = Site::factory()->create();
        foreach ([null, true] as $matched) {
            SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($site))->create(['target_matched' => $matched]);
        }
        foreach ([['active' => false], ['tier' => 'paused']] as $attributes) {
            SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($site)->state($attributes))->create(['target_matched' => false]);
        }
        SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($site))->create([
            'target_matched' => false, 'checked_at' => now()->subDays(36),
        ]);
        $keyword = TrackedKeyword::factory()->for($site)->create();
        SerpSnapshot::factory()->for($keyword)->create(['target_matched' => false, 'checked_at' => now()->subDay()]);
        SerpSnapshot::factory()->for($keyword)->create(['target_matched' => true]);

        $this->assertSame(0, app(SerpInsightService::class)->detectForSite($site));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_ignores_legacy_false_snapshots_without_a_ranking_page(): void
    {
        $site = Site::factory()->create();
        SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($site))->create([
            'target_matched' => false, 'position' => null, 'our_url' => null,
        ]);

        $this->assertSame(0, app(SerpInsightService::class)->detectForSite($site));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_snapshot_age_is_configurable_and_excludes_the_exact_boundary(): void
    {
        config(['monitoring.keyword_serp.insight_max_snapshot_age_days' => 2]);
        $site = Site::factory()->create();
        $snapshot = SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($site))->create([
            'target_matched' => false, 'our_url' => 'https://example.com/other', 'checked_at' => now()->subDays(2),
        ]);
        $service = app(SerpInsightService::class);
        $this->assertSame(0, $service->detectForSite($site));
        $snapshot->update(['checked_at' => now()->subDays(2)->addSecond()]);
        $this->assertSame(1, $service->detectForSite($site));
    }

    public function test_detects_only_eligible_blocks_above_our_best_organic_result_in_batches(): void
    {
        $site = Site::factory()->create();
        foreach ([
            ['snippet', 'featured_snippet', false, null, 3, 1, true],
            ['aio unknown', 'ai_overview', false, null, 3, 1, true],
            ['aio false', 'ai_overview', false, false, 3, 1, true],
            ['paa', 'people_also_ask', true, null, 5, 1, true],
            ['aio cites', 'ai_overview', false, true, 3, 1, true],
            ['own snippet', 'featured_snippet', true, null, 3, 1, true],
            ['too low', 'featured_snippet', false, null, 8, 1, true],
            ['below us', 'people_also_ask', false, null, 3, 9, true],
            ['same rank', 'people_also_ask', false, null, 3, 6, true],
            ['unranked', 'people_also_ask', false, null, null, 1, true],
            ['no organic', 'people_also_ask', false, null, 3, 1, false],
        ] as [$word, $type, $ours, $cites, $position, $absolute, $organic]) {
            $snapshot = SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($site)->state(['keyword' => $word]))->create([
                'position' => $position, 'ai_overview_cites_us' => $cites,
            ]);
            if ($organic) {
                SerpResult::factory()->for($snapshot, 'snapshot')->create(['type' => 'organic', 'is_ours' => true, 'rank_absolute' => 6]);
                SerpResult::factory()->for($snapshot, 'snapshot')->create(['type' => 'organic', 'is_ours' => true, 'rank_absolute' => 10]);
            }
            SerpResult::factory()->count(2)->for($snapshot, 'snapshot')->create(['type' => $type, 'is_ours' => $ours, 'rank_absolute' => $absolute]);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame(1, app(SerpInsightService::class)->detectForSite($site));
        $resultQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => str_starts_with($query['query'], 'select') && str_contains($query['query'], 'serp_results'));
        DB::disableQueryLog();
        $this->assertCount(1, $resultQueries);
        $insight = Insight::withoutGlobalScopes()->sole();
        $this->assertSame(InsightType::SERP_FEATURE_OUTRANKS, $insight->type);
        $this->assertSame(InsightSeverity::INFO, $insight->severity);
        $this->assertSame('4 keyword(s) sit below a Google block', $insight->title);
        $this->assertSame([
            ['keyword' => 'aio false', 'market' => 'en', 'position' => 3, 'features' => ['ai_overview']],
            ['keyword' => 'aio unknown', 'market' => 'en', 'position' => 3, 'features' => ['ai_overview']],
            ['keyword' => 'snippet', 'market' => 'en', 'position' => 3, 'features' => ['featured_snippet']],
            ['keyword' => 'paa', 'market' => 'en', 'position' => 5, 'features' => ['people_also_ask']],
        ], $insight->payload['findings']);
        config(['monitoring.keyword_serp.feature_outrank_max_position' => 2]);
        $this->assertSame(0, app(SerpInsightService::class)->detectForSite($site));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_combines_block_types_using_absolute_ranks_and_ignores_superseded_blocks(): void
    {
        $site = Site::factory()->create();
        $keyword = TrackedKeyword::factory()->for($site)->create(['keyword' => 'blocks']);
        $snapshot = SerpSnapshot::factory()->for($keyword)->create(['position' => 2]);
        SerpResult::factory()->for($snapshot, 'snapshot')->create(['is_ours' => true, 'rank_group' => 2, 'rank_absolute' => 6]);
        foreach (['featured_snippet', 'ai_overview', 'people_also_ask'] as $index => $type) {
            SerpResult::factory()->for($snapshot, 'snapshot')->create(['type' => $type, 'rank_absolute' => $index + 3]);
        }
        $recovered = TrackedKeyword::factory()->for($site)->create();
        $old = SerpSnapshot::factory()->for($recovered)->create(['position' => 2, 'checked_at' => now()->subDay()]);
        SerpResult::factory()->for($old, 'snapshot')->create(['is_ours' => true, 'rank_absolute' => 4]);
        SerpResult::factory()->for($old, 'snapshot')->create(['type' => 'people_also_ask', 'rank_absolute' => 1]);
        SerpSnapshot::factory()->for($recovered)->create(['position' => 2]);

        $this->assertSame(1, app(SerpInsightService::class)->detectForSite($site));
        $this->assertSame([
            ['keyword' => 'blocks', 'market' => 'en', 'position' => 2, 'features' => ['ai_overview', 'featured_snippet', 'people_also_ask']],
        ], Insight::withoutGlobalScopes()->sole()->payload['findings']);
    }

    private function mismatch(Site $site, string $word, int $position = 2): SerpSnapshot
    {
        $keyword = TrackedKeyword::factory()->for($site)->create(['keyword' => $word, 'target_url' => 'https://example.com/target']);

        return SerpSnapshot::factory()->for($keyword)->create([
            'target_matched' => false, 'position' => $position, 'our_url' => 'https://example.com/other',
        ]);
    }

    public function test_unchanged_finding_keeps_its_insight_and_notification_state(): void
    {
        $site = Site::factory()->create();
        $this->mismatch($site, 'alpha');
        $service = app(SerpInsightService::class);
        $this->assertSame(1, $service->detectForSite($site));

        $insight = Insight::withoutGlobalScopes()->sole();
        $notifiedAt = now()->subHour();
        $insight->update(['notified_at' => $notifiedAt, 'snoozed_until' => now()->addDay()]);

        $this->assertSame(1, $service->detectForSite($site));

        $again = Insight::withoutGlobalScopes()->sole();
        $this->assertSame($insight->id, $again->id);
        $this->assertTrue($again->notified_at->equalTo($notifiedAt));
        $this->assertNotNull($again->snoozed_until);
    }

    public function test_same_keywords_with_new_values_update_the_insight_in_place(): void
    {
        $site = Site::factory()->create();
        $snapshot = $this->mismatch($site, 'alpha', 2);
        $service = app(SerpInsightService::class);
        $service->detectForSite($site);
        $insight = Insight::withoutGlobalScopes()->sole();
        $insight->update(['notified_at' => now()]);

        $snapshot->update(['position' => 4]);
        $service->detectForSite($site);

        $again = Insight::withoutGlobalScopes()->sole();
        $this->assertSame($insight->id, $again->id);
        $this->assertNotNull($again->notified_at);
        $this->assertSame(4, $again->payload['findings'][0]['position']);
    }

    public function test_disappeared_finding_is_deleted_and_a_different_one_is_created_unnotified(): void
    {
        $site = Site::factory()->create();
        $first = $this->mismatch($site, 'alpha');
        $service = app(SerpInsightService::class);
        $service->detectForSite($site);
        $old = Insight::withoutGlobalScopes()->sole();
        $old->update(['notified_at' => now()]);

        $first->update(['target_matched' => true]);
        $this->mismatch($site, 'beta');
        $this->assertSame(1, $service->detectForSite($site));

        $this->assertModelMissing($old);
        $new = Insight::withoutGlobalScopes()->sole();
        $this->assertNull($new->notified_at);
        $this->assertSame('beta', $new->payload['findings'][0]['keyword']);

        SerpSnapshot::query()->update(['target_matched' => true]);
        $this->assertSame(0, $service->detectForSite($site));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_failure_while_synchronising_keeps_the_previous_insights(): void
    {
        $site = Site::factory()->create();
        $first = $this->mismatch($site, 'alpha');
        $service = app(SerpInsightService::class);
        $service->detectForSite($site);
        $old = Insight::withoutGlobalScopes()->sole();

        $first->update(['target_matched' => true]);
        $this->mismatch($site, 'beta');
        Insight::creating(fn () => throw new \RuntimeException('boom'));

        try {
            $service->detectForSite($site);
            $this->fail('The failure must propagate.');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertModelExists($old);
        $this->assertDatabaseCount('insights', 1);
    }

    public function test_replaces_only_its_unacknowledged_insights_for_the_exact_team_and_site(): void
    {
        $site = Site::factory()->create();
        $other = Site::factory()->create();
        $this->actingAs(User::factory()->create(['team_id' => $other->team_id]));
        $attributes = ['site_id' => $site->id, 'team_id' => $site->team_id];
        $old = [];
        $kept = [];
        foreach ([InsightType::KEYWORD_TARGET_MISMATCH, InsightType::SERP_FEATURE_OUTRANKS] as $type) {
            $old[] = Insight::factory()->ofType($type)->create($attributes);
            $kept[] = Insight::factory()->ofType($type)->acknowledged()->create($attributes);
            $kept[] = Insight::factory()->ofType($type)->create(['site_id' => $site->id, 'team_id' => $other->team_id]);
            $kept[] = Insight::factory()->ofType($type)->create(['site_id' => $other->id, 'team_id' => $site->team_id]);
        }
        $kept[] = Insight::factory()->ofType(InsightType::KEYWORD_CANNIBALISATION)->create($attributes);
        SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($site))->create(['target_matched' => false, 'our_url' => 'https://example.com/other']);
        SerpSnapshot::factory()->for(TrackedKeyword::factory()->for($other))->create(['target_matched' => false, 'our_url' => 'https://example.com/other']);

        $this->assertSame(1, app(SerpInsightService::class)->detectForSite($site));
        foreach ($old as $insight) {
            $this->assertModelMissing($insight);
        }
        foreach ($kept as $insight) {
            $this->assertModelExists($insight);
        }
        $new = Insight::withoutGlobalScopes()->whereNotIn('id', array_map(fn (Insight $insight): int => $insight->id, $kept))->sole();
        $this->assertSame($site->team_id, $new->team_id);
        $this->assertSame($site->id, $new->site_id);
        $this->assertCount(1, $new->payload['findings']);
        $this->assertSame(now()->toIso8601String(), $new->fresh()->detected_at->toIso8601String());
    }
}
