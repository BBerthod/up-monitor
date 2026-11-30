<?php

namespace Tests\Feature\Services;

use App\DTOs\ClaudeRoutineFireResult;
use App\DTOs\FunctionalResult;
use App\Enums\ChannelType;
use App\Enums\IngestEventLevel;
use App\Enums\IngestEventType;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Jobs\Notifications\SendClaudeRoutineAlert;
use App\Jobs\Notifications\SendEmailNotification;
use App\Jobs\Notifications\SendInsightAlert;
use App\Jobs\SendFunctionalNotification;
use App\Jobs\SendIngestNotification;
use App\Models\DeployEvent;
use App\Models\FunctionalCheck;
use App\Models\IngestEvent;
use App\Models\IngestSource;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Models\User;
use App\Services\Claude\ClaudeRoutineClient;
use App\Services\DeployFailureAlerter;
use App\Services\NotificationService;
use App\Services\SeoAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use Tests\TestCase;

class ClaudeChannelWiringTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->team = Team::factory()->create();
    }

    private function claudeChannel(?Team $team = null, bool $active = true): NotificationChannel
    {
        return NotificationChannel::factory()->for($team ?? $this->team)->create([
            'name' => 'Claude on-call',
            'type' => ChannelType::CLAUDE,
            'is_active' => $active,
            'settings' => [
                'routine_id' => 'trig_test123',
                'token' => Crypt::encryptString('sk-ant-oat01-test'),
                'max_per_hour' => 6,
            ],
        ]);
    }

    private function monitorWith(NotificationChannel ...$channels): Monitor
    {
        $monitor = Monitor::factory()->for($this->team)->create();
        $monitor->notificationChannels()->attach(array_map(fn ($c) => $c->id, $channels));

        return $monitor;
    }

    private function criticalInsight(array $attributes = []): Insight
    {
        return Insight::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'site' => 'srv-example',
            'type' => InsightType::SERVER_HEALTH,
            'severity' => InsightSeverity::CRITICAL,
            'title' => 'Server srv-example: disk at 97.0%',
            'payload' => ['metric' => 'disk'],
            'notified_at' => null,
            'acknowledged_at' => null,
        ], $attributes));
    }

    public function test_monitor_down_dispatches_claude_job_and_up_does_not(): void
    {
        Queue::fake();
        $channel = $this->claudeChannel();
        $monitor = $this->monitorWith($channel);
        $incident = MonitorIncident::factory()->for($monitor)->create();

        app(NotificationService::class)->notifyDown($monitor, $incident);

        Queue::assertPushed(SendClaudeRoutineAlert::class, 1);
        Queue::assertPushed(SendClaudeRoutineAlert::class, fn (SendClaudeRoutineAlert $job) => $job->channel->is($channel)
            && $job->subjectType === 'incident'
            && $job->subjectId === $incident->id);

        Queue::fake();
        $incident->update(['down_notified_at' => now()]);

        app(NotificationService::class)->notifyUp($monitor, $incident);

        Queue::assertNotPushed(SendClaudeRoutineAlert::class);
    }

    public function test_flapping_event_does_not_dispatch_claude_job(): void
    {
        Queue::fake();
        $channel = $this->claudeChannel();
        $monitor = $this->monitorWith($channel);
        $incident = MonitorIncident::factory()->for($monitor)->create();

        $dispatch = new ReflectionMethod(NotificationService::class, 'dispatchForChannel');
        foreach (['flapping', 'stable'] as $event) {
            $dispatch->invoke(app(NotificationService::class), $channel, $event, $monitor, $incident, null, []);
        }

        Queue::assertNotPushed(SendClaudeRoutineAlert::class);
    }

    public function test_critical_server_health_alert_dispatches_claude_job_not_insight_alert(): void
    {
        Queue::fake();
        $claude = $this->claudeChannel();
        NotificationChannel::factory()->slack()->for($this->team)->create(['is_active' => true]);
        $insight = $this->criticalInsight();

        app(SeoAlertService::class)->dispatchForTeam($this->team);

        Queue::assertPushed(SendClaudeRoutineAlert::class, 1);
        Queue::assertPushed(SendClaudeRoutineAlert::class, fn (SendClaudeRoutineAlert $job) => $job->channel->is($claude)
            && $job->subjectType === 'insight'
            && $job->subjectId === $insight->id);
        Queue::assertNotPushed(SendInsightAlert::class, fn (SendInsightAlert $job) => $job->channel->type === ChannelType::CLAUDE);
        Queue::assertPushed(SendInsightAlert::class, fn (SendInsightAlert $job) => $job->channel->type === ChannelType::SLACK);
    }

    public function test_warning_server_health_and_other_insight_types_do_not_dispatch_claude_job(): void
    {
        Queue::fake();
        $this->claudeChannel();
        $this->criticalInsight(['severity' => InsightSeverity::WARNING]);
        $this->criticalInsight(['type' => InsightType::TRAFFIC_CHANGE]);

        app(SeoAlertService::class)->dispatchForTeam($this->team);

        Queue::assertNotPushed(SendClaudeRoutineAlert::class);
        Queue::assertNotPushed(SendInsightAlert::class);
    }

    public function test_critical_reminder_dispatches_claude_job_but_recovery_does_not(): void
    {
        Queue::fake();
        $claude = $this->claudeChannel();

        // Already notified long ago: dispatchForTeam sends a reminder, not a first alert.
        $insight = $this->criticalInsight(['notified_at' => now()->subDays(3)]);

        app(SeoAlertService::class)->dispatchForTeam($this->team);

        Queue::assertPushed(SendClaudeRoutineAlert::class, 1);
        Queue::assertPushed(SendClaudeRoutineAlert::class, fn (SendClaudeRoutineAlert $job) => $job->channel->is($claude)
            && $job->subjectId === $insight->id);
        Queue::assertNotPushed(SendInsightAlert::class, fn (SendInsightAlert $job) => $job->channel->type === ChannelType::CLAUDE);

        Queue::fake();
        app(SeoAlertService::class)->dispatchRecovery($this->criticalInsight(), 'Server srv-example: back to normal');

        Queue::assertNotPushed(SendClaudeRoutineAlert::class);
        Queue::assertNotPushed(SendInsightAlert::class, fn (SendInsightAlert $job) => $job->channel->type === ChannelType::CLAUDE);
    }

    public function test_deploy_failure_dispatches_claude_job_for_active_channels_only(): void
    {
        Queue::fake();
        Notification::fake();
        User::factory()->superAdmin()->create(['team_id' => $this->team->id]);
        $active = $this->claudeChannel();
        $this->claudeChannel(active: false);
        NotificationChannel::factory()->for($this->team)->create(['is_active' => true]);

        $deploy = DeployEvent::create([
            'application_id' => 'app-1',
            'application_name' => 'Example app',
            'deployed_at' => now(),
            'smoke_test_results' => [['url' => 'https://example.com/health', 'passed' => false, 'status_code' => 503, 'error' => 'boom']],
        ]);

        app(DeployFailureAlerter::class)->alert($deploy);

        Queue::assertPushed(SendClaudeRoutineAlert::class, 1);
        Queue::assertPushed(SendClaudeRoutineAlert::class, fn (SendClaudeRoutineAlert $job) => $job->channel->is($active)
            && $job->subjectType === 'deploy'
            && $job->subjectId === $deploy->id);
    }

    public function test_deploy_failure_only_alerts_claude_channels_of_super_admin_teams(): void
    {
        Queue::fake();
        Notification::fake();
        User::factory()->superAdmin()->create(['team_id' => $this->team->id]);
        $adminTeamChannel = $this->claudeChannel();

        // A plain admin of another team still gets the mail, but not the Claude session.
        $otherTeam = Team::factory()->create();
        User::factory()->admin()->create(['team_id' => $otherTeam->id]);
        $this->claudeChannel($otherTeam);

        $deploy = DeployEvent::create([
            'application_id' => 'app-1',
            'application_name' => 'Example app',
            'deployed_at' => now(),
        ]);

        app(DeployFailureAlerter::class)->alert($deploy);

        Queue::assertPushed(SendClaudeRoutineAlert::class, 1);
        Queue::assertPushed(SendClaudeRoutineAlert::class, fn (SendClaudeRoutineAlert $job) => $job->channel->is($adminTeamChannel));
    }

    public function test_deploy_failure_without_admin_alerts_no_claude_channel(): void
    {
        Queue::fake();
        Notification::fake();
        $this->claudeChannel();

        $deploy = DeployEvent::create([
            'application_id' => 'app-1',
            'application_name' => 'Example app',
            'deployed_at' => now(),
        ]);

        app(DeployFailureAlerter::class)->alert($deploy);

        Queue::assertNotPushed(SendClaudeRoutineAlert::class);
    }

    public function test_deploy_failure_alerts_claude_once_per_deploy(): void
    {
        Queue::fake();
        Notification::fake();
        User::factory()->superAdmin()->create(['team_id' => $this->team->id]);
        $this->claudeChannel();
        $deploy = DeployEvent::create([
            'application_id' => 'app-1',
            'application_name' => 'Example app',
            'deployed_at' => now(),
        ]);

        app(DeployFailureAlerter::class)->alert($deploy);
        app(DeployFailureAlerter::class)->alert($deploy);

        Queue::assertPushed(SendClaudeRoutineAlert::class, 1);
    }

    public function test_other_channel_types_are_unchanged(): void
    {
        Queue::fake();
        $email = NotificationChannel::factory()->for($this->team)->create(['is_active' => true]);
        $monitor = $this->monitorWith($email);
        $incident = MonitorIncident::factory()->for($monitor)->create();

        app(NotificationService::class)->notifyDown($monitor, $incident);

        Queue::assertPushed(SendEmailNotification::class, 1);
        Queue::assertNotPushed(SendClaudeRoutineAlert::class);
    }

    public function test_test_notification_on_claude_channel_fires_a_test_text(): void
    {
        $channel = $this->claudeChannel();

        $this->mock(ClaudeRoutineClient::class)
            ->shouldReceive('fire')->once()
            ->withArgs(fn (string $routineId, string $token, string $text) => $routineId === 'trig_test123'
                && $token === 'sk-ant-oat01-test'
                && str_starts_with($text, 'TEST'))
            ->andReturn(new ClaudeRoutineFireResult(ok: true, status: 200, sessionUrl: 'https://claude.ai/code/s1'));

        app(NotificationService::class)->sendTestNotification($channel);
    }

    public function test_ingest_event_on_claude_channel_does_not_throw(): void
    {
        $channel = $this->claudeChannel();
        $event = new IngestEvent(['type' => IngestEventType::LOG, 'level' => IngestEventLevel::CRITICAL, 'message' => 'boom']);

        (new SendIngestNotification($channel, new IngestSource, $event))->handle();

        $this->addToAssertionCount(1);
    }

    public function test_functional_result_on_claude_channel_does_not_throw(): void
    {
        $channel = $this->claudeChannel();

        (new SendFunctionalNotification($channel, new FunctionalCheck, new FunctionalResult(false, 0, [], 'boom')))->handle();

        $this->addToAssertionCount(1);
    }
}
