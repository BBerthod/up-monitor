<?php

namespace Tests\Feature\Jobs;

use App\Jobs\Notifications\SendBusinessKpiDigestNotification;
use App\Jobs\Notifications\SendBusinessKpiNotification;
use App\Jobs\Notifications\SendInsightAlert;
use App\Jobs\Notifications\SendWebhookNotification;
use App\Jobs\SendIngestNotification;
use App\Models\BusinessKpiIncident;
use App\Models\IngestEvent;
use App\Models\IngestSource;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\NotificationLog;
use App\Models\Team;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\UrlSafetyValidator;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The worker logs the exception of every attempt and stores the last one in failed_jobs, before
 * and outside of the job's own failed(). A generic webhook has its secret in the path of its
 * URL, which only the channel can recognize.
 */
class WorkerFailureRedactionTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'fakePathSecret';

    private string $file;

    private NotificationChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'up-log-');
        config(['logging.default' => 'single', 'logging.channels.single.path' => $this->file, 'queue.default' => 'database']);
        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => $type === DNS_A ? [['ip' => '93.184.216.34']] : []);

        $url = 'https://hooks.example.com/in/'.self::SECRET;
        $this->channel = NotificationChannel::factory()->create([
            'team_id' => Team::factory()->create()->id,
            'type' => 'webhook',
            'settings' => ['url' => $url],
        ]);
        Http::fake(fn () => throw new ConnectionException("cURL error 28: Operation timed out for {$url}", 0, new RuntimeException("inner {$url}")));
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        @unlink($this->file);

        parent::tearDown();
    }

    /** @return array<string, array{Closure(NotificationChannel): object}> */
    public static function jobs(): array
    {
        return [
            'monitor' => [function (NotificationChannel $channel): object {
                $monitor = Monitor::factory()->create(['team_id' => $channel->team_id]);

                return new SendWebhookNotification($channel, 'down', $monitor, MonitorIncident::factory()->for($monitor)->create());
            }],
            'ingest' => [function (NotificationChannel $channel): object {
                $source = IngestSource::factory()->create(['team_id' => $channel->team_id]);

                return new SendIngestNotification($channel, $source, IngestEvent::create([
                    'source_id' => $source->id, 'type' => 'log', 'level' => 'critical', 'message' => 'Disk failure', 'occurred_at' => now(), 'created_at' => now(),
                ]));
            }],
            'insight' => [fn (NotificationChannel $channel): object => new SendInsightAlert($channel, Insight::factory()->create(['team_id' => $channel->team_id]))],
            'business KPI' => [fn (NotificationChannel $channel): object => new SendBusinessKpiNotification($channel, 'Clicks dropped', BusinessKpiIncident::create([
                'site' => 'example.com', 'team_id' => $channel->team_id, 'source' => 'gsc', 'metric' => 'clicks', 'severity' => 'major',
                'baseline_value' => 1000, 'current_value' => 500, 'delta_pct' => -50, 'detected_at' => now(),
            ]))],
            'business KPI digest' => [fn (NotificationChannel $channel): object => new SendBusinessKpiDigestNotification($channel, ['count' => 1])],
        ];
    }

    /** @param  Closure(NotificationChannel): object  $job */
    #[DataProvider('jobs')]
    public function test_the_worker_writes_no_channel_secret(Closure $job): void
    {
        $job = $job($this->channel);
        $job->tries = 1;
        // Creating an incident queues its own notifications.
        DB::table('jobs')->delete();
        dispatch($job);

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'notifications', '--once' => true]);

        $log = file_get_contents($this->file);
        $failed = DB::table('failed_jobs')->sole()->exception;
        foreach ([$log, $failed] as $written) {
            $this->assertStringContainsString('cURL error 28: Operation timed out for https://hooks.example.com/***', $written);
            $this->assertStringNotContainsString(self::SECRET, $written);
        }
    }

    public function test_an_alert_that_cannot_be_delivered_writes_no_channel_secret(): void
    {
        // Blocked address: the job fails itself instead of throwing.
        $this->channel->update(['settings' => ['url' => 'http://127.0.0.1/in/'.self::SECRET]]);
        $monitor = Monitor::factory()->create(['team_id' => $this->channel->team_id]);
        $job = new SendWebhookNotification($this->channel, 'down', $monitor, MonitorIncident::factory()->for($monitor)->create());
        DB::table('jobs')->delete();
        dispatch($job);

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'notifications', '--once' => true]);

        $history = NotificationLog::withoutGlobalScopes()->sole()->error_message;
        foreach ([file_get_contents($this->file), DB::table('failed_jobs')->sole()->exception, $history] as $written) {
            $this->assertStringContainsString('Webhook URL blocked', $written);
            $this->assertStringNotContainsString(self::SECRET, $written);
        }
    }

    public function test_the_channel_test_button_logs_no_channel_secret(): void
    {
        $this->mock(NotificationService::class)->shouldReceive('sendTestNotification')
            ->andThrow(new ConnectionException('Timed out for https://hooks.example.com/in/'.self::SECRET));

        $this->actingAs(User::factory()->create(['team_id' => $this->channel->team_id]))
            ->post(route('channels.test', $this->channel))
            ->assertSessionHas('error');

        $log = file_get_contents($this->file);
        $this->assertStringContainsString('Timed out for https://hooks.example.com/***', $log);
        $this->assertStringNotContainsString(self::SECRET, $log);
    }
}
