<?php

namespace Tests\Feature\Jobs;

use App\Jobs\PruneSerpData;
use App\Models\SerpResult;
use App\Models\SerpSnapshot;
use App\Models\SerpTask;
use App\Models\TrackedKeyword;
use App\Models\TrackedKeywordDaily;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PruneSerpDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_table_uses_its_own_retention_and_keeps_boundary_and_recent_rows(): void
    {
        $this->freezeTime();
        config(['monitoring.keyword_serp.retention_days' => [
            'serp_results' => 10,
            'serp_snapshots' => 20,
            'serp_tasks' => 30,
            'tracked_keyword_daily' => 40,
        ]]);
        $keyword = TrackedKeyword::factory()->create();
        $oldTask = SerpTask::factory()->for($keyword)->create(['posted_at' => now()->subDays(31)]);
        $oldSnapshot = SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDays(21)]);
        $resultSnapshot = SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDays(11)]);
        $oldResult = SerpResult::factory()->for($resultSnapshot, 'snapshot')->create();
        $oldDaily = TrackedKeywordDaily::factory()->for($keyword)->create(['day' => now()->subDays(41)->toDateString()]);

        $survivors = [];

        foreach ([0, 1] as $offset) {
            $task = SerpTask::factory()->for($keyword)->create(['posted_at' => now()->subDays(30 - $offset)]);
            $snapshot = SerpSnapshot::factory()->for($keyword)->for($oldTask, 'task')->create(['checked_at' => now()->subDays(20 - $offset)]);
            $recentSnapshot = SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDays(10 - $offset)]);
            $result = SerpResult::factory()->for($recentSnapshot, 'snapshot')->create();
            $daily = TrackedKeywordDaily::factory()->for($keyword)->create(['day' => now()->subDays(40 - $offset)->toDateString()]);
            $survivors[] = [$task, $snapshot, $result, $daily];
        }

        (new PruneSerpData)->handle();

        foreach ([$oldTask, $oldSnapshot, $oldResult, $oldDaily] as $old) {
            $this->assertModelMissing($old);
        }
        $this->assertModelExists($resultSnapshot);
        foreach ($survivors as [$task, $snapshot, $result, $daily]) {
            $this->assertModelExists($task);
            $this->assertModelExists($snapshot);
            $this->assertNull($snapshot->fresh()->serp_task_id);
            $this->assertModelExists($result);
            $this->assertModelExists($daily);
        }
    }

    public function test_expired_snapshots_cascade_even_when_results_have_a_longer_retention(): void
    {
        $this->freezeTime();
        config(['monitoring.keyword_serp.retention_days.serp_results' => 100]);
        config(['monitoring.keyword_serp.retention_days.serp_snapshots' => 20]);
        $snapshot = SerpSnapshot::factory()->create(['checked_at' => now()->subDays(21)]);
        $result = SerpResult::factory()->for($snapshot, 'snapshot')->create();

        (new PruneSerpData)->handle();

        $this->assertModelMissing($snapshot);
        $this->assertModelMissing($result);
    }

    public function test_purges_multiple_batches_and_can_run_again(): void
    {
        $this->freezeTime();
        $snapshot = SerpSnapshot::factory()->create(['checked_at' => now()->subDays(181)]);
        SerpResult::factory()->count(1001)->for($snapshot, 'snapshot')->create();
        $recent = SerpResult::factory()->create();
        $before = $recent->fresh()->getAttributes();

        (new PruneSerpData)->handle();
        (new PruneSerpData)->handle();

        $this->assertDatabaseCount('serp_results', 1);
        $this->assertSame($before, $recent->fresh()->getAttributes());
        $this->assertModelExists($snapshot);
    }
}
