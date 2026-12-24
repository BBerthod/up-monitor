<?php

namespace Tests\Feature\Services;

use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\NotificationChannel;
use App\Models\NotificationLog;
use App\Models\Server;
use App\Models\Site;
use App\Models\Team;
use App\Services\CheckService;
use App\Support\CircuitBreaker;
use App\Support\UrlSafetyValidator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * Follows a down alert from the failing check to the channel, through a real queue
 * (database driver) and a moving clock: an outage is either announced once, or
 * leaves a failed row in the notification history.
 */
class LostDownAlertTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, int> HTTP status answered by each host */
    private array $statuses = [];

    /** @var list<string> titles accepted by ntfy */
    private array $delivered = [];

    private Team $team;

    private NotificationChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfMinute());
        Cache::flush();
        config([
            'queue.default' => 'database',
            'monitoring.notification_cooldown_minutes' => 5,
            'monitoring.flap_window_minutes' => 10,
            'monitoring.flapping.min_incidents' => 4,
            'monitoring.server_correlation_window_seconds' => 120,
            'monitoring.server_correlation_storm_threshold' => 3,
            'monitoring.server_heartbeat_correlation_max_age_seconds' => 900,
        ]);
        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => $type === DNS_A
            ? [['ip' => '93.184.216.34']]
            : []);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $host = parse_url($request->url(), PHP_URL_HOST);
            $status = $this->statuses[$host] ?? 200;

            if ($host === 'ntfy.sh' && $status === 200) {
                $this->delivered[] = $request['title'];
            }

            return Http::response('body', $status);
        });

        $this->team = Team::factory()->create();
        $this->channel = NotificationChannel::factory()->ntfy()->for($this->team)->create();
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        parent::tearDown();
    }

    // ── 1. Channel cut by the circuit breaker ────────────────────────────────

    public function test_alert_of_a_cut_channel_is_requeued_and_sent_once_when_the_channel_is_back(): void
    {
        $monitor = $this->monitor('shop.example.com');
        $this->cutChannel();

        $this->failChecks($monitor, 3);
        $this->pass(minutes: 10);
        $this->assertSame([], $this->delivered);

        $this->pass(minutes: 10);

        $this->assertSame(['[Up] shop.example.com is Down'], $this->delivered);
        $this->assertSame([['down', 'sent']], $this->history());
    }

    public function test_alert_of_a_channel_that_never_comes_back_leaves_a_failed_row(): void
    {
        $monitor = $this->monitor('shop.example.com');
        $this->cutChannel(hours: 48);

        $this->failChecks($monitor, 3);
        $this->pass(minutes: 7 * 60, stepMinutes: 10);

        $this->assertSame([], $this->delivered);
        $this->assertSame([['down', 'failed']], $this->history());
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_requeued_alert_is_not_sent_for_a_finished_outage_and_no_orphan_recovery_follows(): void
    {
        $monitor = $this->monitor('shop.example.com');
        $this->cutChannel();

        $this->failChecks($monitor, 3);
        $this->pass(minutes: 2);
        $this->check($monitor, 200);
        $this->pass(minutes: 20);

        $this->assertSame([], $this->delivered);
        $this->assertSame([['down', 'failed']], $this->history());
        $this->assertStringContainsString('ended', NotificationLog::withoutGlobalScopes()->sole()->error_message);
    }

    public function test_requeued_alert_does_not_follow_the_recovery_when_the_channel_is_already_back(): void
    {
        $monitor = $this->monitor('shop.example.com');
        $this->cutChannel();
        $this->failChecks($monitor, 3);
        $this->work();

        // The channel is back before the postponed alert runs, and the site recovers in between.
        CircuitBreaker::reset("notification:{$this->channel->id}");
        $this->travel(10)->seconds();
        $this->check($monitor, 200);
        $this->pass(minutes: 5);

        $this->assertSame([], $this->delivered);
        $this->assertSame([['down', 'failed']], $this->history());
    }

    public function test_retry_after_a_failed_send_is_dropped_once_the_outage_is_over(): void
    {
        $monitor = $this->monitor('shop.example.com');
        $this->statuses['ntfy.sh'] = 500;
        $this->failChecks($monitor, 3);
        $this->work();

        $this->statuses['ntfy.sh'] = 200;
        $this->travel(10)->seconds();
        $this->check($monitor, 200);
        $this->pass(minutes: 5);

        $this->assertSame([], $this->delivered);
        $this->assertSame([['down', 'failed']], $this->history());
    }

    public function test_requeued_alerts_of_a_relapse_are_sent_only_once(): void
    {
        $monitor = $this->monitor('shop.example.com');
        $this->cutChannel();
        $this->failChecks($monitor, 3);
        $this->pass(minutes: 1);
        $this->check($monitor, 200);
        $this->work();

        // Same incident reopened, long enough to cross the threshold and the cooldown again.
        for ($i = 0; $i < 30; $i++) {
            $this->pass(minutes: 1);
            $this->check($monitor, 500);
        }
        $this->pass(minutes: 5);

        $this->assertSame(['[Up] shop.example.com is Down'], $this->delivered);
    }

    public function test_a_late_recovery_of_an_announced_outage_is_still_sent(): void
    {
        $monitor = $this->monitor('shop.example.com');
        $this->failChecks($monitor, 3);
        $this->work();
        $this->cutChannel();

        $this->check($monitor, 200);
        $this->pass(minutes: 20);

        $this->assertSame(['[Up] shop.example.com is Down', '[Up] shop.example.com is Up'], $this->delivered);
    }

    // ── 2. One site stays down after a server-wide outage ────────────────────

    public function test_the_site_that_stays_down_after_a_server_outage_is_announced_once(): void
    {
        $server = Server::factory()->for($this->team)->create();
        $monitors = collect(range(1, 10))->map(fn (int $i) => $this->monitor("site{$i}.example.com", $server));

        for ($i = 0; $i < 6; $i++) {
            $monitors->each(fn (Monitor $monitor) => $this->check($monitor, 500));
            $this->pass(minutes: 1);
        }
        $this->assertSame(['[Up] site1.example.com is Down'], $this->delivered);

        $monitors->take(9)->each(fn (Monitor $monitor) => $this->check($monitor, 200));
        for ($i = 0; $i < 10; $i++) {
            $this->check($monitors->last(), 500);
            $this->pass(minutes: 1);
        }

        $this->assertSame(
            ['[Up] site1.example.com is Down', '[Up] site1.example.com is Up', '[Up] site10.example.com is Down'],
            $this->delivered,
        );
    }

    // ── 3. The check that crosses the threshold is lost ──────────────────────

    public function test_next_check_alerts_once_when_the_check_crossing_the_threshold_was_lost(): void
    {
        $monitor = $this->monitor('shop.example.com');
        $this->failChecks($monitor, 2);

        // The third check was stored, then its job died before the incident logic.
        $this->travel(1)->minutes();
        MonitorCheck::factory()->for($monitor)->create(['status' => 'down', 'status_code' => 500, 'checked_at' => now()]);

        for ($i = 0; $i < 10; $i++) {
            $this->travel(1)->minutes();
            $this->check($monitor, 500);
            $this->work();
        }

        $this->assertSame(['[Up] shop.example.com is Down'], $this->delivered);
    }

    public function test_next_check_alerts_when_the_crossing_check_failed_while_queueing_the_alert(): void
    {
        $monitor = $this->monitor('shop.example.com');
        $this->failChecks($monitor, 2);

        // The queue refuses the job once: nothing may record this outage as announced.
        Queue::extend('broken', fn () => throw new RuntimeException('queue unreachable'));
        config(['queue.connections.broken' => ['driver' => 'broken'], 'queue.default' => 'broken']);
        $failure = null;
        try {
            $this->failChecks($monitor, 1);
        } catch (RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertSame('queue unreachable', $failure);
        config(['queue.default' => 'database']);

        $this->failChecks($monitor, 3);
        $this->work();

        $this->assertSame(['[Up] shop.example.com is Down'], $this->delivered);
    }

    public function test_owed_alert_only_follows_an_outage_past_its_own_threshold(): void
    {
        $monitors = collect(range(1, 3))->map(fn (int $i) => $this->monitor("shared{$i}.example.com"));

        // Shared outage: the inbox knows it at once, no site has reached its own threshold.
        for ($i = 0; $i < 2; $i++) {
            $monitors->each(fn (Monitor $monitor) => $this->check($monitor, 500));
            $this->pass(minutes: 1);
        }
        $this->assertCount(1, $this->uptimeInsights());
        $this->assertSame([], $this->delivered);

        // One site stays down and its threshold check is lost: one alert, and still one insight.
        $monitors->take(2)->each(fn (Monitor $monitor) => $this->check($monitor, 200));
        $this->travel(1)->minutes();
        MonitorCheck::factory()->for($monitors->last())->create(['status' => 'down', 'status_code' => 500, 'checked_at' => now()]);
        $this->failChecks($monitors->last(), 3);
        $this->work();

        $this->assertSame(['[Up] shared3.example.com is Down'], $this->delivered);
        $this->assertCount(1, $this->uptimeInsights());
    }

    // ── 4. Outage, recovery, new outage within the cooldown ──────────────────

    public function test_lasting_relapse_within_the_cooldown_is_announced_once(): void
    {
        foreach ([1, 3] as $alertAfter) {
            $this->delivered = [];
            $host = "relapse{$alertAfter}.example.com";
            $monitor = $this->monitor($host, alertAfter: $alertAfter);

            $this->failChecks($monitor, $alertAfter);
            $this->pass(minutes: 1);
            $this->check($monitor, 200);
            $this->work();

            for ($i = 0; $i < 12; $i++) {
                $this->pass(minutes: 1);
                $this->check($monitor, 500);
            }
            $this->work();

            $this->assertSame(["[Up] {$host} is Down", "[Up] {$host} is Up", "[Up] {$host} is Down"], $this->delivered);
        }
    }

    public function test_relapse_of_a_rarely_checked_site_does_not_wait_for_its_next_check(): void
    {
        config(['monitoring.flap_window_minutes' => 0]);
        $monitor = $this->monitor('shop.example.com', alertAfter: 1);
        $this->failChecks($monitor, 1);
        $this->pass(minutes: 1);
        $this->check($monitor, 200);
        $this->pass(minutes: 1);
        $this->check($monitor, 500);

        $this->pass(minutes: 6);

        $this->assertSame(
            ['[Up] shop.example.com is Down', '[Up] shop.example.com is Up', '[Up] shop.example.com is Down'],
            $this->delivered,
        );
    }

    public function test_short_relapse_within_the_cooldown_stays_quiet(): void
    {
        $monitor = $this->monitor('shop.example.com', alertAfter: 1);
        $this->failChecks($monitor, 1);
        $this->pass(minutes: 1);
        $this->check($monitor, 200);
        $this->pass(minutes: 1);
        $this->check($monitor, 500);
        $this->pass(minutes: 1);
        $this->check($monitor, 200);
        $this->pass(minutes: 15);

        $this->assertSame(['[Up] shop.example.com is Down', '[Up] shop.example.com is Up'], $this->delivered);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function monitor(string $host, ?Server $server = null, int $alertAfter = 3): Monitor
    {
        $site = $server ? Site::factory()->for($this->team)->create(['server_id' => $server->id]) : null;
        $monitor = Monitor::factory()->for($this->team)->create([
            'name' => $host,
            'url' => "https://{$host}",
            'method' => 'GET',
            'expected_status_code' => 200,
            'alert_after_failures' => $alertAfter,
            'critical_threshold_ms' => null,
            'site_id' => $site?->id,
        ]);
        $monitor->notificationChannels()->attach($this->channel);

        return $monitor;
    }

    private function check(Monitor $monitor, int $status): void
    {
        // checked_at has no sub-second precision: two checks never share a second.
        $this->travel(1)->seconds();
        $this->statuses[parse_url($monitor->url, PHP_URL_HOST)] = $status;
        app(CheckService::class)->check($monitor->fresh());
    }

    private function failChecks(Monitor $monitor, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->travel(1)->minutes();
            $this->check($monitor, 500);
        }
    }

    private function cutChannel(int $hours = 0): void
    {
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure("notification:{$this->channel->id}", 5, $hours > 0 ? $hours * 3600 : 900);
        }
    }

    /** Runs every job that is due now, like the production workers do. */
    private function work(): void
    {
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'monitors,notifications,default',
            '--stop-when-empty' => true,
            '--tries' => 3,
            '--sleep' => 0,
            '--timeout' => 0,
            '--memory' => 4096,
        ]);
    }

    private function pass(int $minutes, int $stepMinutes = 1): void
    {
        for ($i = 0; $i < $minutes; $i += $stepMinutes) {
            $this->work();
            $this->travel($stepMinutes)->minutes();
        }
        $this->work();
    }

    /** @return Collection<int, Insight> */
    private function uptimeInsights(): Collection
    {
        return Insight::withoutGlobalScopes()->where('type', InsightType::UPTIME_INCIDENT->value)->get();
    }

    /** @return list<array{string, string}> */
    private function history(): array
    {
        return NotificationLog::withoutGlobalScopes()->orderBy('id')->get()
            ->map(fn (NotificationLog $log): array => [$log->event, $log->status])
            ->all();
    }
}
