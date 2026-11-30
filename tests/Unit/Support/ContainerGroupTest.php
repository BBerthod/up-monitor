<?php

namespace Tests\Unit\Support;

use App\Models\ServerContainer;
use App\Support\Containers\ContainerGroup;
use PHPUnit\Framework\TestCase;

class ContainerGroupTest extends TestCase
{
    public function test_dokploy_prefix_takes_precedence(): void
    {
        foreach (['swarm', 'compose', 'standalone'] as $kind) {
            $container = new ServerContainer(['kind' => $kind, 'name' => 'dokploy-traefik']);

            $this->assertSame('dokploy', ContainerGroup::for($container));
            $this->assertSame('dokploy', $container->group());
        }
    }

    public function test_swarm_databases_are_grouped_together(): void
    {
        foreach (['mysql-x', 'mariadb-x', 'postgres-x', 'redis-x', 'mongo-x'] as $name) {
            $container = new ServerContainer(['kind' => 'swarm', 'name' => $name]);

            $this->assertSame('databases', ContainerGroup::for($container));
        }
    }

    public function test_other_swarm_services_are_apps(): void
    {
        $container = new ServerContainer(['kind' => 'swarm', 'name' => 'app-x']);

        $this->assertSame('apps', ContainerGroup::for($container));
    }

    public function test_compose_and_standalone_containers_are_compose(): void
    {
        foreach (['compose', 'standalone'] as $kind) {
            $container = new ServerContainer(['kind' => $kind, 'name' => 'mysql-x']);

            $this->assertSame('compose', ContainerGroup::for($container));
        }
    }
}
