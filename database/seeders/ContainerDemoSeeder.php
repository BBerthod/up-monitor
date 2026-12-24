<?php

namespace Database\Seeders;

use App\Enums\ContainerEventType;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\ContainerEvent;
use App\Models\ContainerMetric;
use App\Models\Insight;
use App\Models\Server;
use App\Models\ServerContainer;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ContainerDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('ContainerDemoSeeder cannot run in production.');

            return;
        }

        $server = DB::transaction(function (): Server {
            $team = Team::orderBy('id')->first();
            if ($team === null) {
                $team = Team::create(['name' => 'Example team']);
                User::updateOrCreate(['email' => 'demo@example.com'], [
                    'name' => 'Demo Example', 'team_id' => $team->id,
                    'password' => Str::password(),
                ]);
            }
            $server = Server::withoutGlobalScopes()->firstOrCreate([
                'team_id' => $team->id, 'name' => 'containers-example',
            ], ['is_active' => true]);

            for ($i = 0; $i < 40; $i++) {
                $name = match (true) {
                    $i < 3 => 'dokploy-example-'.$i,
                    $i < 8 => 'postgres-example-'.$i,
                    $i < 30 => 'app-example-'.$i,
                    default => 'shop-example-'.$i,
                };
                $kind = $i < 30 ? 'swarm' : 'compose';
                $limit = in_array($i, [5, 6, 7], true) ? null : 1024;
                $memory = in_array($i, [1, 2], true) ? 900 : 100 + $i * 11;
                $container = ServerContainer::updateOrCreate([
                    'server_id' => $server->id, 'key' => $kind === 'compose' ? 'compose:shop-example/'.$name : 'swarm:'.$name,
                ], [
                    'name' => $name, 'kind' => $kind, 'project' => $kind === 'compose' ? 'shop-example' : null,
                    'image' => 'example.com/app-example:latest', 'image_size_mb' => 256,
                    'state' => $i === 39 ? 'exited' : 'running', 'health' => $i % 4 === 0 ? 'none' : 'healthy',
                    'replicas_running' => $kind === 'swarm' ? 1 : null,
                    'replicas_desired' => $kind === 'swarm' ? 1 : null,
                    'cpu_percent' => $i / 10, 'mem_used_mb' => $i === 39 ? 0 : $memory, 'mem_limit_mb' => $limit,
                    'started_at' => now()->subDays(7), 'last_seen_at' => now(), 'removed_at' => null,
                    'exit_code' => $i === 39 ? 0 : null, 'restart_count' => $i === 0 ? 3 : 0,
                ]);
                $container->metrics()->delete();
                $metrics = [];
                for ($point = 0; $point <= 7 * 24 * 12; $point++) {
                    $metrics[] = [
                        'server_container_id' => $container->id,
                        'cpu_percent' => round($i / 10 + (sin($point / 12) + 1) / 2, 2),
                        'mem_used_mb' => $i === 39 ? 0 : max(0, $memory + (int) (25 * sin($point / 24))),
                        'mem_limit_mb' => $limit, 'captured_at' => now()->subMinutes((7 * 24 * 12 - $point) * 5),
                    ];
                }
                foreach (array_chunk($metrics, 500) as $chunk) {
                    ContainerMetric::insert($chunk);
                }
                for ($day = 0; $day < 7; $day++) {
                    // Keep one deployment per 24-hour window, with only six recent services.
                    $minutesAgo = $day * 1440 + 181 + ($i * 37 + $day * 53) % 1259;
                    if ($day === 0 && $i >= 1 && $i <= 6) {
                        $minutesAgo = 10 + ($i - 1) * 32;
                    }
                    ContainerEvent::updateOrCreate([
                        'server_container_id' => $container->id, 'type' => ContainerEventType::DEPLOY,
                        'source_ref' => 'demo-deploy-'.$day,
                    ], ['occurred_at' => now()->subMinutes($minutesAgo), 'exit_code' => null, 'message' => 'Example deployment']);
                }
                if ($i === 0) {
                    for ($oom = 0; $oom < 2; $oom++) {
                        ContainerEvent::updateOrCreate([
                            'server_container_id' => $container->id, 'type' => ContainerEventType::OOM,
                            'source_ref' => 'demo-oom-'.$oom,
                        ], ['occurred_at' => now()->subMinutes(10 + $oom * 15), 'exit_code' => 137, 'message' => 'Example OOM']);
                    }
                    $insight = Insight::withoutGlobalScopes()->where('team_id', $team->id)
                        ->where('server_id', $server->id)->ofType(InsightType::CONTAINER_HEALTH)
                        ->where('payload->container_key', $container->key)->where('payload->rule', 'oom_repeated')
                        ->first() ?? new Insight;
                    $insight->fill([
                        'team_id' => $team->id, 'server_id' => $server->id, 'type' => InsightType::CONTAINER_HEALTH,
                        'site' => 'example.com', 'severity' => InsightSeverity::CRITICAL, 'title' => 'Repeated OOM on '.$name,
                        'payload' => ['rule' => 'oom_repeated', 'server_id' => $server->id, 'server_name' => $server->name,
                            'container_key' => $container->key, 'container_name' => $name, 'project' => null, 'value' => 2, 'threshold' => 2],
                        'impact_score' => 90, 'detected_at' => now(), 'acknowledged_at' => null, 'snoozed_until' => null,
                    ])->save();
                }
            }

            return $server;
        });

        Cache::put("containers:host:{$server->id}", [
            'mem_total_mb' => 32768, 'nproc' => 8, 'captured_at' => now()->toIso8601String(),
        ], now()->addDay());
        Cache::put("containers:last:{$server->id}", now()->toIso8601String(), now()->addDay());
    }
}
