<?php

namespace Tests\Unit\Models;

use App\Models\Monitor;
use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonitorDueForCheckTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_one_minute_monitor_checked_fifty_seconds_ago_is_due_at_the_next_minute(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:01:00'));

        $team = Team::factory()->create();
        $due = Monitor::factory()->for($team)->create([
            'is_active' => true,
            'interval' => 1,
            'last_checked_at' => Carbon::parse('2026-11-10 12:00:10'),
        ]);

        $ids = Monitor::withoutGlobalScopes()->dueForCheck()->pluck('id');

        $this->assertTrue($ids->contains($due->id));
    }

    public function test_one_minute_monitor_already_checked_this_minute_is_not_due(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:01:40'));

        $team = Team::factory()->create();
        Monitor::factory()->for($team)->create([
            'is_active' => true,
            'interval' => 1,
            'last_checked_at' => Carbon::parse('2026-11-10 12:01:05'),
        ]);

        $this->assertCount(0, Monitor::withoutGlobalScopes()->dueForCheck()->get());
    }

    public function test_five_minute_monitor_is_not_due_after_four_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:04:00'));

        $team = Team::factory()->create();
        Monitor::factory()->for($team)->create([
            'is_active' => true,
            'interval' => 5,
            'last_checked_at' => Carbon::parse('2026-11-10 12:00:10'),
        ]);

        $this->assertCount(0, Monitor::withoutGlobalScopes()->dueForCheck()->get());
    }

    public function test_five_minute_monitor_is_due_after_five_truncated_minutes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:05:00'));

        $team = Team::factory()->create();
        $due = Monitor::factory()->for($team)->create([
            'is_active' => true,
            'interval' => 5,
            'last_checked_at' => Carbon::parse('2026-11-10 12:00:10'),
        ]);

        $ids = Monitor::withoutGlobalScopes()->dueForCheck()->pluck('id');

        $this->assertTrue($ids->contains($due->id));
    }
}
