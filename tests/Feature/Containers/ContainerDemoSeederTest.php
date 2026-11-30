<?php

namespace Tests\Feature\Containers;

use Database\Seeders\ContainerDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ContainerDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seeder_refuses_to_run_in_production(): void
    {
        Cache::flush();
        $this->app->instance('env', 'production');

        $this->artisan('db:seed', ['--class' => ContainerDemoSeeder::class, '--force' => true])
            ->expectsOutput('ContainerDemoSeeder cannot run in production.')
            ->assertSuccessful();

        foreach (['teams', 'users', 'servers', 'server_containers', 'container_metrics', 'container_events', 'insights'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertNull(Cache::get('containers:host:1'));
        $this->assertNull(Cache::get('containers:last:1'));
    }
}
