<?php

namespace Database\Factories;

use App\Models\MonitorReport;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

class MonitorReportFactory extends Factory
{
    protected $model = MonitorReport::class;

    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'run_id' => fake()->unique()->bothify('run-########'),
            'run_at' => now(),
            'scope' => 'all',
            'organization' => null,
            'verdict' => 'ok',
            'counts' => ['crit' => 0, 'high' => 0, 'warn' => 0, 'info' => 0],
            'artifact_url' => null,
            'site_aliases' => [],
            'payload' => ['todo' => [], 'sites' => []],
        ];
    }
}
