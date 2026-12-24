<?php

namespace Database\Factories;

use App\Models\Server;
use App\Models\ServerContainer;
use Illuminate\Database\Eloquent\Factories\Factory;

class ServerContainerFactory extends Factory
{
    protected $model = ServerContainer::class;

    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'kind' => 'standalone',
            'project' => null,
            'name' => 'app-'.fake()->unique()->word(),
            'key' => fn (array $attributes): string => match ($attributes['kind']) {
                'swarm' => 'swarm:'.$attributes['name'],
                'compose' => 'compose:'.$attributes['project'].'/'.$attributes['name'],
                default => 'container:'.$attributes['name'],
            },
            'image' => 'registry/app-example:latest',
            'image_size_mb' => 256,
            'state' => 'running',
            'health' => 'healthy',
            'replicas_running' => null,
            'replicas_desired' => null,
            'update_state' => null,
            'service_updated_at' => null,
            'container_id' => substr(fake()->sha256(), 0, 12),
            'restart_count' => 0,
            'exit_code' => null,
            'started_at' => now()->subHour(),
            'cpu_percent' => 0.4,
            'mem_used_mb' => 222,
            'mem_limit_mb' => 512,
            'unhealthy_streak' => 0,
            'down_since' => null,
            'partial_since' => null,
            'mem_high_since' => null,
            'cpu_high_since' => null,
            'last_seen_at' => now(),
            'removed_at' => null,
        ];
    }

    public function swarm(): static
    {
        return $this->state(fn (array $attributes): array => [
            'kind' => 'swarm',
            'project' => null,
            'replicas_running' => 1,
            'replicas_desired' => 1,
            'update_state' => 'completed',
            'service_updated_at' => now()->subHour(),
        ]);
    }

    public function compose(string $project): static
    {
        return $this->state(fn (array $attributes): array => [
            'kind' => 'compose',
            'project' => $project,
            'replicas_running' => null,
            'replicas_desired' => null,
            'update_state' => null,
            'service_updated_at' => null,
        ]);
    }

    public function noLimit(): static
    {
        return $this->state(fn (array $attributes): array => [
            'mem_limit_mb' => null,
        ]);
    }

    public function nearLimit(): static
    {
        return $this->state(function (array $attributes): array {
            $limit = $attributes['mem_limit_mb'] ?: 512;

            return [
                'mem_limit_mb' => $limit,
                'mem_used_mb' => (int) round($limit * 0.9),
            ];
        });
    }
}
