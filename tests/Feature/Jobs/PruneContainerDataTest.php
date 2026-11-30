<?php

namespace Tests\Feature\Jobs;

use App\Jobs\PruneContainerData;
use App\Models\ContainerEvent;
use App\Models\ContainerMetric;
use App\Models\ServerContainer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PruneContainerDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_prunes_old_metrics(): void
    {
        $container = ServerContainer::factory()->create();

        $old = ContainerMetric::factory()->for($container, 'serverContainer')->create([
            'captured_at' => now()->subDays(31),
        ]);

        $recent = ContainerMetric::factory()->for($container, 'serverContainer')->create([
            'captured_at' => now()->subDays(29),
        ]);

        (new PruneContainerData)->handle();

        $this->assertDatabaseMissing('container_metrics', ['id' => $old->id]);
        $this->assertDatabaseHas('container_metrics', ['id' => $recent->id]);
    }

    public function test_prunes_old_events(): void
    {
        $container = ServerContainer::factory()->create();

        $old = ContainerEvent::factory()->for($container, 'serverContainer')->create([
            'occurred_at' => now()->subDays(91),
        ]);

        $recent = ContainerEvent::factory()->for($container, 'serverContainer')->create([
            'occurred_at' => now()->subDays(89),
        ]);

        (new PruneContainerData)->handle();

        $this->assertDatabaseMissing('container_events', ['id' => $old->id]);
        $this->assertDatabaseHas('container_events', ['id' => $recent->id]);
    }

    public function test_deletes_services_removed_for_more_than_seven_days(): void
    {
        $container = ServerContainer::factory()->create([
            'removed_at' => now()->subDays(8),
        ]);

        $metric = ContainerMetric::factory()->for($container, 'serverContainer')->create([
            'captured_at' => now()->subDays(1),
        ]);

        $event = ContainerEvent::factory()->for($container, 'serverContainer')->create([
            'occurred_at' => now()->subDays(1),
        ]);

        (new PruneContainerData)->handle();

        $this->assertDatabaseMissing('server_containers', ['id' => $container->id]);
        $this->assertDatabaseMissing('container_metrics', ['id' => $metric->id]);
        $this->assertDatabaseMissing('container_events', ['id' => $event->id]);
    }

    public function test_keeps_recent_rows(): void
    {
        $active = ServerContainer::factory()->create([
            'removed_at' => null,
        ]);

        $recentlyRemoved = ServerContainer::factory()->create([
            'removed_at' => now()->subDays(6),
        ]);

        $activeMetric = ContainerMetric::factory()->for($active, 'serverContainer')->create([
            'captured_at' => now()->subDays(1),
        ]);

        $removedMetric = ContainerMetric::factory()->for($recentlyRemoved, 'serverContainer')->create([
            'captured_at' => now()->subDays(1),
        ]);

        $activeEvent = ContainerEvent::factory()->for($active, 'serverContainer')->create([
            'occurred_at' => now()->subDays(1),
        ]);

        $removedEvent = ContainerEvent::factory()->for($recentlyRemoved, 'serverContainer')->create([
            'occurred_at' => now()->subDays(1),
        ]);

        (new PruneContainerData)->handle();

        $this->assertDatabaseHas('server_containers', ['id' => $active->id]);
        $this->assertDatabaseHas('server_containers', ['id' => $recentlyRemoved->id]);
        $this->assertDatabaseHas('container_metrics', ['id' => $activeMetric->id]);
        $this->assertDatabaseHas('container_metrics', ['id' => $removedMetric->id]);
        $this->assertDatabaseHas('container_events', ['id' => $activeEvent->id]);
        $this->assertDatabaseHas('container_events', ['id' => $removedEvent->id]);
    }
}
