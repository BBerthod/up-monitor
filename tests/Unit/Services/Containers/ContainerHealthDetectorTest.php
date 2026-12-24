<?php

namespace Tests\Unit\Services\Containers;

use App\Enums\ContainerEventType;
use App\Enums\InsightDomain;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Jobs\Notifications\SendInsightAlert;
use App\Models\ContainerEvent;
use App\Models\Insight;
use App\Models\NotificationChannel;
use App\Models\Server;
use App\Models\ServerContainer;
use App\Models\Site;
use App\Services\Containers\ContainerHealthDetector;
use App\Services\TriageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ContainerHealthDetectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        Queue::fake();
    }

    public static function rules(): array
    {
        return [
            'service_down' => ['service_down', 'critical', 2, 2],
            'replicas_partial' => ['replicas_partial', 'warning', 5, 5],
            'crash_loop' => ['crash_loop', 'critical', 3, 3],
            'oom' => ['oom', 'warning', 1, 1],
            'oom_repeated_hour' => ['oom_repeated', 'critical', ['hour' => 2, 'week' => 2], ['hour' => 2, 'week' => 3]],
            'oom_repeated_week' => ['oom_repeated_week', 'critical', ['hour' => 0, 'week' => 3], ['hour' => 2, 'week' => 3]],
            'unhealthy' => ['unhealthy', 'warning', 2, 2],
            'memory_high' => ['memory_high', 'warning', 90, 90],
            'memory_unbounded' => ['memory_unbounded', 'warning', 10, 10],
            'cpu_sustained' => ['cpu_sustained', 'warning', 50.0, 50],
            'rollback' => ['rollback', 'critical', 'rollback_completed', 'completed after a new deployment'],
            'stopped_failed' => ['stopped_failed', 'warning', 1, 0],
        ];
    }

    public static function scenarios(): array
    {
        return array_map(fn (array $case): array => [$case[0]], self::rules());
    }

    #[DataProvider('rules')]
    public function test_rule_triggers_at_threshold(string $scenario, string $severity, mixed $value, mixed $threshold): void
    {
        [$server, $c] = $this->scenario($scenario);
        $rule = $this->rule($scenario);

        app(ContainerHealthDetector::class)->evaluate($server, collect([$c]));

        $insight = $this->alert($c, $rule);
        $this->assertNotNull($insight);
        $this->assertSame(InsightType::CONTAINER_HEALTH, $insight->type);
        $this->assertSame($severity, $insight->severity->value);
        $this->assertSame($server->id, $insight->server_id);
        $this->assertSame($server->name, $insight->site);
        $this->assertEquals([
            'rule' => $rule, 'server_id' => $server->id, 'server_name' => $server->name,
            'container_key' => $c->key, 'container_name' => $c->name, 'project' => $c->project,
            'value' => $value, 'threshold' => $threshold,
        ], $insight->payload);
        $state = collect(app(ContainerHealthDetector::class)->ruleStates($c))->keyBy('rule')[$rule];
        $this->assertSame('triggered', $state['status']);
        $this->assertSame($severity, $state['severity']);
        $this->assertNotEmpty($state['label']);
        $this->assertNotEmpty($state['when']);
    }

    #[DataProvider('scenarios')]
    public function test_rule_does_not_trigger_just_below_threshold(string $scenario): void
    {
        [$server, $c] = $this->scenario($scenario, below: true);

        app(ContainerHealthDetector::class)->evaluate($server, collect([$c]));

        $this->assertNull($this->alert($c, $this->rule($scenario)));
        $state = collect(app(ContainerHealthDetector::class)->ruleStates($c))->keyBy('rule')[$this->rule($scenario)];
        $this->assertSame('ok', $state['status']);
        $this->assertNull($state['severity']);
    }

    #[DataProvider('scenarios')]
    public function test_rule_resolves_and_dispatches_recovery_if_notified(string $scenario): void
    {
        [$server, $c] = $this->scenario($scenario);
        $channel = NotificationChannel::factory()->telegram()->create(['team_id' => $server->team_id]);
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, $this->rule($scenario));
        $insight->update(['notified_at' => now()]);
        Cache::put(TriageService::cacheKey($server->team_id), ['example' => true]);
        $this->recover($c, $scenario);

        $detector->evaluate($server, collect([$c->fresh()]));
        $detector->evaluate($server, collect([$c->fresh()]));

        $this->assertNotNull($insight->fresh()->acknowledged_at);
        $this->assertNull(Cache::get(TriageService::cacheKey($server->team_id)));
        Queue::assertPushed(SendInsightAlert::class, fn (SendInsightAlert $job): bool => $job->insight->is($insight)
            && $job->channel->is($channel) && $job->kind === 'recovery');
        Queue::assertPushed(SendInsightAlert::class, 1);
    }

    public function test_service_down_respects_deploy_grace(): void
    {
        [$server, $c] = $this->scenario('service_down');
        $c->update(['update_state' => 'updating']);
        $detector = app(ContainerHealthDetector::class);
        $this->assertSame(0, $detector->evaluate($server, collect([$c])));
        $c->update(['update_state' => 'completed']);
        $this->event($c, ContainerEventType::DEPLOY, now()->subSeconds(119));
        $this->assertSame(0, $detector->evaluate($server, collect([$c])));

        $this->travel(1)->seconds();
        $this->assertSame(1, $detector->evaluate($server, collect([$c])));
    }

    public function test_partial_replicas_respect_deploy_grace(): void
    {
        [$server, $c] = $this->scenario('replicas_partial');
        $c->update(['update_state' => 'updating']);
        $detector = app(ContainerHealthDetector::class);
        $this->assertSame(0, $detector->evaluate($server, collect([$c])));
        $c->update(['update_state' => 'completed']);
        $this->event($c, ContainerEventType::DEPLOY, now()->subSeconds(119));
        $this->assertSame(0, $detector->evaluate($server, collect([$c])));
        $this->travel(1)->seconds();
        $this->assertSame(1, $detector->evaluate($server, collect([$c])));
    }

    public function test_start_first_update_raises_no_alert(): void
    {
        [$server, $c] = $this->scenario('service_down');
        $c->update(['replicas_running' => 2, 'down_since' => null, 'update_state' => 'updating']);
        $this->event($c, ContainerEventType::DEPLOY, now());
        $detector = app(ContainerHealthDetector::class);
        $this->assertSame(0, $detector->evaluate($server, collect([$c])));
        $this->travel(61)->seconds();
        $c->update(['replicas_running' => 1, 'update_state' => 'completed']);
        $this->assertSame(0, $detector->evaluate($server, collect([$c])));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_oom_repeated_resolves_plain_oom(): void
    {
        [$server, $c] = $this->scenario('oom');
        $c->events()->update(['occurred_at' => now()->subMinute()]);
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $plain = $this->alert($c, 'oom');
        $this->event($c, ContainerEventType::OOM, now());

        $this->assertSame(1, $detector->evaluate($server, collect([$c])));
        $this->assertNotNull($plain->fresh()->acknowledged_at);
        $this->assertSame(InsightSeverity::CRITICAL, $this->alert($c, 'oom_repeated')->severity);
        $this->assertSame('ok', collect($detector->ruleStates($c))->keyBy('rule')['oom']['status']);
    }

    public function test_alert_carries_the_site_of_the_container(): void
    {
        [$server, $c] = $this->scenario('service_down');
        $site = Site::factory()->create(['team_id' => $server->team_id]);
        $c->update(['site_id' => $site->id]);

        app(ContainerHealthDetector::class)->evaluate($server, collect([$c->fresh()]));
        $this->assertSame($site->id, $this->alert($c, 'service_down')->site_id);

        $c->update(['site_id' => null]);
        app(ContainerHealthDetector::class)->evaluate($server, collect([$c->fresh()]));
        $this->assertNull($this->alert($c, 'service_down')->site_id);
    }

    public function test_memory_high_skips_containers_without_limit(): void
    {
        [$server, $c] = $this->scenario('memory_high');
        foreach ([null, 0] as $limit) {
            $c->update(['mem_limit_mb' => $limit]);
            $this->assertSame(0, app(ContainerHealthDetector::class)->evaluate($server, collect([$c])));
        }
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_memory_unbounded_never_fires_for_a_container_with_a_limit(): void
    {
        [$server, $c] = $this->scenario('memory_unbounded');
        $c->update(['mem_limit_mb' => 1000, 'mem_used_mb' => 500]);

        $this->assertSame(0, app(ContainerHealthDetector::class)->evaluate($server, collect([$c])));
        $this->assertNull($this->alert($c, 'memory_unbounded'));
    }

    public function test_memory_unbounded_stays_open_between_resolve_and_trigger_thresholds(): void
    {
        [$server, $c] = $this->scenario('memory_unbounded');
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'memory_unbounded');

        $c->update(['mem_used_mb' => 90]); // 9 %: under the trigger, over the resolve threshold.
        $detector->evaluate($server, collect([$c]));

        $this->assertNull($insight->fresh()->acknowledged_at);
        $this->assertSame('triggered', collect($detector->ruleStates($c))->keyBy('rule')['memory_unbounded']['status']);
    }

    public function test_memory_unbounded_resolves_below_the_resolve_threshold(): void
    {
        [$server, $c] = $this->scenario('memory_unbounded');
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'memory_unbounded');

        $c->update(['mem_used_mb' => 79]); // 7.9 %.
        $detector->evaluate($server, collect([$c]));

        $this->assertNotNull($insight->fresh()->acknowledged_at);
    }

    public function test_memory_unbounded_resolves_once_a_limit_is_set(): void
    {
        [$server, $c] = $this->scenario('memory_unbounded');
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'memory_unbounded');

        $c->update(['mem_limit_mb' => 512]);
        $detector->evaluate($server, collect([$c]));

        $this->assertNotNull($insight->fresh()->acknowledged_at);
    }

    public function test_memory_unbounded_needs_the_host_memory_to_fire_or_resolve(): void
    {
        [$server, $c] = $this->scenario('memory_unbounded');
        $detector = app(ContainerHealthDetector::class);
        Cache::forget("containers:host:{$server->id}");
        $this->assertSame(0, $detector->evaluate($server, collect([$c])));
        $this->assertNull($this->alert($c, 'memory_unbounded'));

        Cache::put("containers:host:{$server->id}", ['mem_total_mb' => 1000, 'nproc' => 4, 'captured_at' => now()->toIso8601String()], 86400);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'memory_unbounded');
        $this->assertNotNull($insight);

        Cache::forget("containers:host:{$server->id}");
        $detector->evaluate($server, collect([$c]));
        $this->assertNull($insight->fresh()->acknowledged_at);
    }

    public function test_cpu_sustained_does_not_fire_just_below_the_host_share(): void
    {
        [$server, $c] = $this->scenario('cpu_sustained');
        // 49.75 %: the ingestor starts no clock under the trigger threshold.
        $c->update(['cpu_percent' => 199, 'cpu_high_since' => null]);

        $this->assertSame(0, app(ContainerHealthDetector::class)->evaluate($server, collect([$c])));
        $this->assertNull($this->alert($c, 'cpu_sustained'));
    }

    public function test_cpu_sustained_respects_deploy_grace(): void
    {
        [$server, $c] = $this->scenario('cpu_sustained');
        $c->update(['update_state' => 'updating']);
        $detector = app(ContainerHealthDetector::class);
        $this->assertSame(0, $detector->evaluate($server, collect([$c])));
        $c->update(['update_state' => 'completed']);
        $this->event($c, ContainerEventType::DEPLOY, now()->subSeconds(119));
        $this->assertSame(0, $detector->evaluate($server, collect([$c])));

        $this->travel(1)->seconds();
        $this->assertSame(1, $detector->evaluate($server, collect([$c])));
    }

    public function test_cpu_sustained_stays_open_between_resolve_and_trigger_thresholds(): void
    {
        [$server, $c] = $this->scenario('cpu_sustained');
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'cpu_sustained');

        $c->update(['cpu_percent' => 180]); // 45 %: under the trigger, over the resolve threshold.
        $detector->evaluate($server, collect([$c]));

        $this->assertNull($insight->fresh()->acknowledged_at);
        $this->assertSame('triggered', collect($detector->ruleStates($c))->keyBy('rule')['cpu_sustained']['status']);
    }

    public function test_cpu_sustained_resolves_below_the_resolve_threshold(): void
    {
        [$server, $c] = $this->scenario('cpu_sustained');
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'cpu_sustained');

        $c->update(['cpu_percent' => 159]); // 39.75 %.
        $detector->evaluate($server, collect([$c]));

        $this->assertNotNull($insight->fresh()->acknowledged_at);
    }

    public function test_cpu_sustained_needs_the_host_core_count_to_fire_or_resolve(): void
    {
        [$server, $c] = $this->scenario('cpu_sustained');
        $detector = app(ContainerHealthDetector::class);
        Cache::forget("containers:host:{$server->id}");
        $this->assertSame(0, $detector->evaluate($server, collect([$c])));
        $this->assertNull($this->alert($c, 'cpu_sustained'));

        Cache::put("containers:host:{$server->id}", ['mem_total_mb' => 1000, 'nproc' => 4, 'captured_at' => now()->toIso8601String()], 86400);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'cpu_sustained');
        $this->assertNotNull($insight);

        Cache::put("containers:host:{$server->id}", ['mem_total_mb' => 1000, 'nproc' => 0, 'captured_at' => now()->toIso8601String()], 86400);
        $detector->evaluate($server, collect([$c]));
        $this->assertNull($insight->fresh()->acknowledged_at);

        Cache::forget("containers:host:{$server->id}");
        $detector->evaluate($server, collect([$c]));
        $this->assertNull($insight->fresh()->acknowledged_at);
    }

    public function test_one_open_insight_per_container_and_rule(): void
    {
        [$server, $c] = $this->scenario('memory_high');
        $detector = app(ContainerHealthDetector::class);
        $this->assertSame(1, $detector->evaluate($server, collect([$c])));
        $insight = $this->alert($c, 'memory_high');
        $this->travel(1)->minutes();
        $c->update(['mem_used_mb' => 95, 'name' => 'app-example-updated']);

        $this->assertSame(0, $detector->evaluate($server, collect([$c])));
        $this->assertDatabaseCount('insights', 1);
        $this->assertEquals($insight->detected_at, $insight->fresh()->detected_at);
        $this->assertSame(95, $insight->fresh()->payload['value']);
        $this->assertStringContainsString('app-example-updated', $insight->fresh()->title);
        $this->assertSame('app-example-updated', $insight->fresh()->payload['container_name']);
    }

    public function test_exited_zero_compose_container_raises_nothing(): void
    {
        [$server, $c] = $this->scenario('stopped_failed');
        $c->update(['exit_code' => 0]);
        $this->assertSame(0, app(ContainerHealthDetector::class)->evaluate($server, collect([$c])));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_crash_loop_counts_restarts_and_crashes_and_waits_for_a_quiet_window(): void
    {
        [$server, $c] = $this->scenario('crash_loop');
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'crash_loop');
        $this->travel(1)->seconds(); // One of the three events leaves the window.
        $detector->evaluate($server, collect([$c]));
        $this->assertNull($insight->fresh()->acknowledged_at);
        $this->assertSame('triggered', collect($detector->ruleStates($c))->keyBy('rule')['crash_loop']['status']);
        $this->travel(15)->minutes();
        $detector->evaluate($server, collect([$c]));
        $this->assertNotNull($insight->fresh()->acknowledged_at);
    }

    public function test_memory_high_compares_unrounded_percentage(): void
    {
        [$server, $c] = $this->scenario('memory_high');
        $c->update(['mem_used_mb' => 899, 'mem_limit_mb' => 1000]);
        $this->assertSame(0, app(ContainerHealthDetector::class)->evaluate($server, collect([$c])));
    }

    public function test_rollback_requires_a_new_completed_deployment_and_stays_manually_acknowledged(): void
    {
        [$server, $c] = $this->scenario('rollback');
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'rollback');
        $c->update(['update_state' => 'completed']);
        $detector->evaluate($server, collect([$c]));
        $this->assertNull($insight->fresh()->acknowledged_at);
        $insight->update(['acknowledged_at' => now()]);
        $this->assertSame(0, $detector->evaluate($server, collect([$c])));
        $this->assertDatabaseCount('insights', 1);

        $this->travel(1)->minutes();
        $this->event($c, ContainerEventType::ROLLBACK, now());
        $c->update(['update_state' => 'rollback_completed']);
        $this->assertSame(1, $detector->evaluate($server, collect([$c])));
    }

    public function test_removed_containers_are_ignored_and_their_insights_resolved_even_outside_the_snapshot(): void
    {
        [$server, $c] = $this->scenario('service_down');
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'service_down');
        $stale = clone $c;
        $c->update(['removed_at' => now()]);
        $this->assertSame(0, $detector->evaluate($server, collect()));
        $this->assertNotNull($insight->fresh()->acknowledged_at);
        $this->assertSame(0, $detector->evaluate($server, collect([$stale])));
        foreach ($detector->ruleStates($c) as $state) {
            $this->assertSame('ok', $state['status']);
        }
    }

    public function test_unnotified_resolution_sends_no_recovery(): void
    {
        [$server, $c] = $this->scenario('memory_high');
        NotificationChannel::factory()->telegram()->create(['team_id' => $server->team_id]);
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $this->recover($c, 'memory_high');
        $detector->evaluate($server, collect([$c]));
        Queue::assertNotPushed(SendInsightAlert::class);
    }

    public function test_alerts_are_isolated_by_server_container_and_rule(): void
    {
        [$server, $c] = $this->scenario('memory_high');
        $other = ServerContainer::factory()->for($server)->create([
            'name' => 'app-example-other', 'mem_limit_mb' => 100, 'mem_used_mb' => 95, 'mem_high_since' => now()->subMinutes(10),
        ]);
        [$otherServer, $otherHostContainer] = $this->scenario('memory_high');
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c, $other]));
        $detector->evaluate($otherServer, collect([$otherHostContainer]));
        $this->event($c, ContainerEventType::OOM, now());
        $this->assertSame(1, $detector->evaluate($server, collect([$c, $other])));
        $this->assertDatabaseCount('insights', 4);
        $this->recover($c, 'memory_high');
        $detector->evaluate($server, collect([$c]));
        $this->assertNotNull($this->alert($other, 'memory_high'));
        $this->assertNotNull($this->alert($otherHostContainer, 'memory_high'));
        $this->assertNotNull($this->alert($c, 'oom'));
    }

    public function test_stopped_failed_requires_a_running_service_in_the_same_project_and_server(): void
    {
        [$server, $c] = $this->scenario('stopped_failed');
        $server->containers()->where('id', '!=', $c->id)->update(['state' => 'exited']);
        ServerContainer::factory()->compose('other-example')->for($server)->create(['name' => 'web']);
        $otherServer = Server::factory()->withoutMonitoring()->create(['name' => 'other-example']);
        ServerContainer::factory()->compose('app-example')->for($otherServer)->create(['name' => 'web']);

        $this->assertSame(0, app(ContainerHealthDetector::class)->evaluate($server, collect([$c])));
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_stopped_failed_stays_open_until_running_or_removed(): void
    {
        [$server, $c] = $this->scenario('stopped_failed');
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'stopped_failed');
        $server->containers()->where('id', '!=', $c->id)->update(['state' => 'exited']);
        $detector->evaluate($server, collect([$c]));
        $this->assertNull($insight->fresh()->acknowledged_at);
        $c->update(['removed_at' => now()]);
        $detector->evaluate($server, collect());
        $this->assertNotNull($insight->fresh()->acknowledged_at);
    }

    public function test_stopped_container_keeping_an_unhealthy_status_does_not_trigger(): void
    {
        [$server, $c] = $this->scenario('unhealthy');
        $c->update(['state' => 'exited', 'unhealthy_streak' => 1919]);

        $this->assertSame(0, app(ContainerHealthDetector::class)->evaluate($server, collect([$c])));
        $this->assertNull($this->alert($c, 'unhealthy'));
        $state = collect(app(ContainerHealthDetector::class)->ruleStates($c))->keyBy('rule')['unhealthy'];
        $this->assertSame('ok', $state['status']);
    }

    public function test_open_unhealthy_alert_is_resolved_when_the_container_stops(): void
    {
        [$server, $c] = $this->scenario('unhealthy');
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'unhealthy');
        $this->assertNotNull($insight);

        $c->update(['state' => 'exited']);
        $detector->evaluate($server, collect([$c->fresh()]));

        $this->assertNotNull($insight->fresh()->acknowledged_at);
        $this->assertNull($this->alert($c, 'unhealthy'));
    }

    public function test_running_unhealthy_container_still_triggers(): void
    {
        [$server, $c] = $this->scenario('unhealthy');
        $this->assertSame('running', $c->state);

        $this->assertSame(1, app(ContainerHealthDetector::class)->evaluate($server, collect([$c])));
        $this->assertNotNull($this->alert($c, 'unhealthy'));
    }

    public function test_deployment_grace_does_not_resolve_an_existing_outage(): void
    {
        [$server, $c] = $this->scenario('service_down');
        $detector = app(ContainerHealthDetector::class);
        $detector->evaluate($server, collect([$c]));
        $insight = $this->alert($c, 'service_down');
        $c->update(['update_state' => 'updating']);
        $detector->evaluate($server, collect([$c]));
        $this->assertNull($insight->fresh()->acknowledged_at);
    }

    public function test_memory_high_uses_configured_percentage_and_duration(): void
    {
        [$server, $c] = $this->scenario('memory_high');
        config(['monitoring.container_health.memory_high_percent' => 80, 'monitoring.container_health.memory_high_minutes' => 5]);
        $c->update(['mem_used_mb' => 80, 'mem_high_since' => now()->subSeconds(299)]);
        $detector = app(ContainerHealthDetector::class);
        $this->assertSame(0, $detector->evaluate($server, collect([$c])));
        $this->travel(1)->seconds();
        $this->assertSame(1, $detector->evaluate($server, collect([$c])));
        $this->assertSame(80, $this->alert($c, 'memory_high')->payload['threshold']);
    }

    public function test_events_in_the_future_do_not_trigger_alerts(): void
    {
        $server = Server::factory()->withoutMonitoring()->create(['name' => 'app-example']);
        $c = ServerContainer::factory()->swarm()->for($server)->create(['name' => 'app-example']);
        foreach ([ContainerEventType::OOM, ContainerEventType::CRASH, ContainerEventType::RESTART, ContainerEventType::ROLLBACK] as $type) {
            $this->event($c, $type, now()->addMinute());
        }
        $this->assertSame(0, app(ContainerHealthDetector::class)->evaluate($server, collect([$c])));
    }

    public function test_container_health_enum_metadata(): void
    {
        $this->assertSame('Container health', InsightType::CONTAINER_HEALTH->label());
        $this->assertSame(InsightDomain::INFRASTRUCTURE, InsightType::CONTAINER_HEALTH->domain());
        $this->assertSame(5, InsightType::CONTAINER_HEALTH->businessWeight());
    }

    private function scenario(string $rule, bool $below = false): array
    {
        $server = Server::factory()->withoutMonitoring()->create(['name' => 'app-example']);
        $c = ServerContainer::factory()->swarm()->for($server)->create(['name' => 'app-example']);
        switch ($rule) {
            case 'service_down':
                $c->update(['replicas_running' => 0, 'down_since' => now()->subSeconds($below ? 119 : 120)]);
                break;
            case 'replicas_partial':
                $c->update(['replicas_desired' => 2, 'partial_since' => now()->subSeconds($below ? 299 : 300)]);
                break;
            case 'crash_loop':
                $this->event($c, ContainerEventType::CRASH, now()->subSeconds($below ? 900 : 899));
                $this->event($c, ContainerEventType::RESTART, now()->subMinutes(5));
                $this->event($c, ContainerEventType::RESTART, now());
                break;
            case 'oom':
                $this->event($c, ContainerEventType::OOM, $below ? now()->subHours(24) : now()->subHours(24)->addSecond());
                break;
            case 'oom_repeated':
                $this->event($c, ContainerEventType::OOM, now()->subSeconds($below ? 3600 : 3599));
                $this->event($c, ContainerEventType::OOM, now());
                break;
            case 'oom_repeated_week':
                $this->event($c, ContainerEventType::OOM, $below ? now()->subDays(7) : now()->subDays(7)->addSecond());
                $this->event($c, ContainerEventType::OOM, now()->subDays(2));
                $this->event($c, ContainerEventType::OOM, now()->subDays(3));
                break;
            case 'unhealthy':
                $c->update(['health' => 'unhealthy', 'unhealthy_streak' => $below ? 1 : 2]);
                break;
            case 'memory_high':
                $c->update(['mem_limit_mb' => 100, 'mem_used_mb' => 90, 'mem_high_since' => now()->subSeconds($below ? 599 : 600)]);
                break;
            case 'memory_unbounded':
                Cache::put("containers:host:{$server->id}", ['mem_total_mb' => 1000, 'nproc' => 4, 'captured_at' => now()->toIso8601String()], 86400);
                $c->update(['mem_limit_mb' => null, 'mem_used_mb' => $below ? 99 : 100]);
                break;
            case 'cpu_sustained':
                Cache::put("containers:host:{$server->id}", ['mem_total_mb' => 1000, 'nproc' => 4, 'captured_at' => now()->toIso8601String()], 86400);
                $c->update(['cpu_percent' => 200, 'cpu_high_since' => now()->subSeconds($below ? 899 : 900)]);
                break;
            case 'rollback':
                $c->update(['update_state' => 'rollback_completed']);
                $this->event($c, ContainerEventType::DEPLOY, now()->subMinutes(4));
                if (! $below) {
                    $this->event($c, ContainerEventType::ROLLBACK, now()->subMinutes(3));
                }
                break;
            case 'stopped_failed':
                $c->update([
                    'kind' => 'compose', 'project' => 'app-example', 'key' => 'compose:app-example/cron',
                    'state' => 'exited', 'exit_code' => $below ? 0 : 1, 'down_since' => now()->subSeconds(120),
                ]);
                ServerContainer::factory()->compose('app-example')->for($server)->create(['name' => 'web']);
                break;
        }

        return [$server, $c];
    }

    private function recover(ServerContainer $c, string $scenario): void
    {
        switch ($scenario) {
            case 'service_down':
            case 'replicas_partial':
                $c->update(['replicas_running' => $c->replicas_desired, 'down_since' => null, 'partial_since' => null]);
                break;
            case 'crash_loop':
                $this->travel(15)->minutes();
                break;
            case 'oom':
                $this->travel(24)->hours();
                break;
            case 'oom_repeated':
                $this->travel(1)->hours();
                break;
            case 'oom_repeated_week':
                $this->travel(7)->days();
                break;
            case 'unhealthy':
                $c->update(['health' => 'healthy', 'unhealthy_streak' => 0]);
                break;
            case 'memory_high':
                $c->update(['mem_used_mb' => 89, 'mem_high_since' => null]);
                break;
            case 'memory_unbounded':
                $c->update(['mem_used_mb' => 79]);
                break;
            case 'cpu_sustained':
                $c->update(['cpu_percent' => 159, 'cpu_high_since' => null]); // 39.75 %.
                break;
            case 'rollback':
                $this->travel(1)->minutes();
                $this->event($c, ContainerEventType::DEPLOY, now());
                $c->update(['update_state' => 'completed']);
                break;
            case 'stopped_failed':
                $c->update(['state' => 'running', 'exit_code' => 0]);
                break;
        }
    }

    private function event(ServerContainer $c, ContainerEventType $type, $when): void
    {
        ContainerEvent::factory()->for($c, 'serverContainer')->create(['type' => $type, 'occurred_at' => $when]);
    }

    private function rule(string $scenario): string
    {
        return $scenario === 'oom_repeated_week' ? 'oom_repeated' : $scenario;
    }

    private function alert(ServerContainer $c, string $rule): ?Insight
    {
        return Insight::withoutGlobalScopes()->where('type', InsightType::CONTAINER_HEALTH->value)
            ->where('payload->server_id', $c->server_id)->where('payload->container_key', $c->key)
            ->where('payload->rule', $rule)->whereNull('acknowledged_at')->first();
    }
}
