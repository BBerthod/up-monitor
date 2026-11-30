<?php

namespace Tests\Feature\Models;

use App\Models\SerpResult;
use App\Models\SerpSnapshot;
use App\Models\SerpTask;
use App\Models\TrackedKeyword;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SerpDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_snapshots_expose_results_task_casts_and_latest_check(): void
    {
        $keyword = TrackedKeyword::factory()->create();
        $task = SerpTask::factory()->for($keyword)->create(['cost_usd' => '0.001234']);
        $latest = SerpSnapshot::factory()->for($keyword)->for($task, 'task')->create([
            'checked_at' => '2026-11-14 10:00:00',
            'features' => ['organic', 'ai_overview'],
            'target_matched' => true,
            'has_ai_overview' => true,
            'ai_overview_cites_us' => false,
        ]);
        SerpSnapshot::factory()->for($keyword)->create(['checked_at' => '2026-11-13 10:00:00']);
        $result = SerpResult::factory()->for($latest, 'snapshot')->create(['is_ours' => true]);

        $this->assertTrue($keyword->latestSnapshot->is($latest));
        $this->assertCount(2, $keyword->snapshots);
        $this->assertTrue($keyword->serpTasks->sole()->is($task));
        $this->assertTrue($task->trackedKeyword->is($keyword));
        $this->assertTrue($latest->task->is($task));
        $this->assertTrue($latest->results->sole()->is($result));
        $this->assertSame(['organic', 'ai_overview'], $latest->fresh()->features);
        $this->assertTrue($latest->fresh()->target_matched);
        $this->assertTrue($latest->fresh()->has_ai_overview);
        $this->assertFalse($latest->fresh()->ai_overview_cites_us);
        $this->assertTrue($result->fresh()->is_ours);
        $this->assertSame('0.001234', $task->fresh()->cost_usd);
        $this->assertInstanceOf(CarbonInterface::class, $task->fresh()->posted_at);
        $this->assertInstanceOf(CarbonInterface::class, $latest->fresh()->checked_at);
        $this->assertNull($task->fresh()->completed_at);
        $task->update(['completed_at' => now(), 'status' => SerpTask::STATUS_DONE]);
        $this->assertInstanceOf(CarbonInterface::class, $task->fresh()->completed_at);
    }

    public function test_spending_counts_all_statuses_in_the_current_utc_month_only(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 00:30:00', 'Europe/Paris'));

        try {
            $keyword = TrackedKeyword::factory()->create();
            foreach ([
                ['2026-10-31 23:59:59', '9.000000', SerpTask::STATUS_DONE],
                ['2026-11-01 00:00:00', '0.001234', SerpTask::STATUS_POSTED],
                ['2026-11-14 10:00:00', '0.002345', SerpTask::STATUS_DONE],
                ['2026-11-30 23:59:59', '0.003456', SerpTask::STATUS_FAILED],
                ['2026-12-01 00:00:00', '8.000000', SerpTask::STATUS_POSTED],
            ] as [$postedAt, $cost, $status]) {
                SerpTask::factory()->for($keyword)->create([
                    'posted_at' => $postedAt, 'cost_usd' => $cost, 'status' => $status,
                ]);
            }

            $this->assertEqualsWithDelta(0.007035, SerpTask::spentThisMonth(), 0.0000001);
            $this->assertEqualsWithDelta(0.002345, (float) SerpTask::spentBetween(
                Carbon::parse('2026-11-14 11:00:00', 'Europe/Paris'),
                Carbon::parse('2026-11-14 11:00:01', 'Europe/Paris'),
            )->sum('cost_usd'), 0.0000001);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_tasks_take_the_keyword_site_and_team_and_survive_keyword_deletion(): void
    {
        $keyword = TrackedKeyword::factory()->create();
        $other = TrackedKeyword::factory()->create();
        $task = SerpTask::factory()->for($keyword)->create(['cost_usd' => '0.500000']);
        SerpTask::factory()->for($other)->create(['cost_usd' => '0.250000']);
        $teamId = $keyword->site->team_id;
        $this->assertSame(['site_id' => $keyword->site_id, 'team_id' => $teamId], $task->fresh()->only('site_id', 'team_id'));
        $this->assertTrue($task->site->is($keyword->site));

        $keyword->delete();

        $this->assertNull($task->fresh()->tracked_keyword_id);
        $this->assertNull($task->fresh()->trackedKeyword);
        $this->assertSame($teamId, $task->fresh()->team_id);
        $this->assertEqualsWithDelta(0.5, SerpTask::spentThisMonth($teamId), 0.0000001);
        $this->assertEqualsWithDelta(0.75, SerpTask::spentThisMonth(), 0.0000001);
    }

    public function test_spending_is_zero_without_tasks(): void
    {
        $this->assertSame(0.0, SerpTask::spentThisMonth());
    }

    public function test_provider_task_ids_are_unique_within_each_provider(): void
    {
        $keyword = TrackedKeyword::factory()->create();
        SerpTask::factory()->for($keyword)->create(['provider' => 'dataforseo', 'provider_task_id' => 'shared-id']);
        SerpTask::factory()->for($keyword)->create(['provider' => 'litescrape', 'provider_task_id' => 'shared-id']);
        $this->assertDatabaseCount('serp_tasks', 2);

        $this->expectException(QueryException::class);
        SerpTask::factory()->for($keyword)->create(['provider' => 'dataforseo', 'provider_task_id' => 'shared-id']);
    }

    public function test_deleting_a_task_preserves_its_snapshot_and_deleting_a_keyword_cascades(): void
    {
        $keyword = TrackedKeyword::factory()->create();
        $task = SerpTask::factory()->for($keyword)->create();
        $snapshot = SerpSnapshot::factory()->for($keyword)->for($task, 'task')->create();
        $result = SerpResult::factory()->for($snapshot, 'snapshot')->create();

        $task->delete();

        $this->assertNull($snapshot->fresh()->serp_task_id);
        $this->assertModelExists($result);
        $keyword->delete();
        $this->assertModelMissing($snapshot);
        $this->assertModelMissing($result);
    }
}
