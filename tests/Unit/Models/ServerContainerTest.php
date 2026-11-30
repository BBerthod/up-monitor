<?php

namespace Tests\Unit\Models;

use App\Models\ContainerEvent;
use App\Models\ContainerMetric;
use App\Models\Server;
use App\Models\ServerContainer;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServerContainerTest extends TestCase
{
    use RefreshDatabase;

    public function test_mem_ratio_is_null_without_limit(): void
    {
        $container = new ServerContainer(['mem_used_mb' => 222, 'mem_limit_mb' => null]);

        $this->assertNull($container->memRatio());

        $container->mem_limit_mb = 0;

        $this->assertNull($container->memRatio());

        $container->mem_limit_mb = 512;

        $this->assertSame(0.43, $container->memRatio());
    }

    public function test_active_scope_excludes_removed(): void
    {
        $active = ServerContainer::factory()->create();
        ServerContainer::factory()->create(['removed_at' => now()]);

        $this->assertSame([$active->id], ServerContainer::active()->pluck('id')->all());
    }

    public function test_for_team_excludes_other_teams(): void
    {
        $team = Team::factory()->create();
        $otherTeam = Team::factory()->create();
        $server = Server::factory()->create(['team_id' => $team->id]);
        $otherServer = Server::factory()->create(['team_id' => $otherTeam->id]);
        $container = ServerContainer::factory()->for($server)->create();
        $otherContainer = ServerContainer::factory()->for($otherServer)->create();

        $this->actingAs(User::factory()->create(['team_id' => $team->id]));

        $this->assertSame([$container->id], ServerContainer::forTeam($team->id)->pluck('id')->all());
        $this->assertSame([$otherContainer->id], ServerContainer::forTeam($otherTeam->id)->pluck('id')->all());
    }

    public function test_cascade_delete_from_server(): void
    {
        $server = Server::factory()->create();
        $container = ServerContainer::factory()->for($server)->create();
        $metric = ContainerMetric::factory()->for($container)->create();
        $event = ContainerEvent::factory()->for($container)->create();

        $this->assertTrue($server->containers->contains($container));
        $this->assertTrue($container->metrics->contains($metric));
        $this->assertTrue($container->events->contains($event));

        $server->delete();

        $this->assertModelMissing($container);
        $this->assertModelMissing($metric);
        $this->assertModelMissing($event);
    }
}
