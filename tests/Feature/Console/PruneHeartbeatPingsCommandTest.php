<?php

namespace Tests\Feature\Console;

use App\Models\Heartbeat;
use App\Models\HeartbeatPing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PruneHeartbeatPingsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_deletes_only_pings_older_than_the_retention_window(): void
    {
        $heartbeat = Heartbeat::factory()->create();
        $old = HeartbeatPing::factory()->for($heartbeat)->create(['created_at' => now()->subDays(91)]);
        $recent = HeartbeatPing::factory()->for($heartbeat)->create(['created_at' => now()->subDays(89)]);

        $this->artisan('heartbeats:prune-pings')->assertExitCode(0);

        $this->assertNull(HeartbeatPing::find($old->id));
        $this->assertNotNull(HeartbeatPing::find($recent->id));
    }

    public function test_retention_comes_from_config(): void
    {
        config(['monitoring.heartbeats.ping_retention_days' => 7]);
        $heartbeat = Heartbeat::factory()->create();
        HeartbeatPing::factory()->for($heartbeat)->create(['created_at' => now()->subDays(8)]);
        $kept = HeartbeatPing::factory()->for($heartbeat)->create(['created_at' => now()->subDays(6)]);

        $this->artisan('heartbeats:prune-pings')->assertExitCode(0);

        $this->assertSame([$kept->id], HeartbeatPing::query()->pluck('id')->all());
    }
}
