<?php

namespace Tests\Feature\Jobs;

use App\Jobs\DispatchChecks;
use App\Jobs\RunCheck;
use App\Models\Monitor;
use App\Models\Team;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RunCheckUniquenessTest extends TestCase
{
    use RefreshDatabase;

    public function test_run_check_is_unique_per_monitor(): void
    {
        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create();

        $job = new RunCheck($monitor);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame((string) $monitor->id, $job->uniqueId());
        $this->assertSame(60, $job->uniqueFor);
    }

    public function test_dispatching_run_check_twice_for_the_same_monitor_queues_once(): void
    {
        Queue::fake();

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->for($team)->create();

        RunCheck::dispatch($monitor);
        RunCheck::dispatch($monitor);

        Queue::assertPushed(RunCheck::class, 1);
    }

    public function test_dispatch_checks_does_not_accumulate_run_check_jobs_for_the_same_monitor(): void
    {
        Queue::fake();

        $team = Team::factory()->create();
        Monitor::factory()->for($team)->create([
            'is_active' => true,
            'last_checked_at' => null,
        ]);

        (new DispatchChecks)->handle();
        (new DispatchChecks)->handle();

        Queue::assertPushed(RunCheck::class, 1);
    }

    public function test_two_monitors_each_get_their_own_run_check(): void
    {
        Queue::fake();

        $team = Team::factory()->create();
        Monitor::factory()->count(2)->for($team)->create([
            'is_active' => true,
            'last_checked_at' => null,
        ]);

        (new DispatchChecks)->handle();
        (new DispatchChecks)->handle();

        Queue::assertPushed(RunCheck::class, 2);
    }
}
