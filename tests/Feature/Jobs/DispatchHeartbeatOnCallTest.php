<?php

namespace Tests\Feature\Jobs;

use App\Enums\InsightType;
use App\Jobs\DispatchHeartbeatOnCall;
use App\Models\Heartbeat;
use App\Models\HeartbeatOnCallDelivery;
use App\Models\Insight;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Services\HeartbeatOnCallService;
use App\Support\UrlSafetyValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DispatchHeartbeatOnCallTest extends TestCase
{
    use RefreshDatabase;

    private Heartbeat $heartbeat;

    private NotificationChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->travelTo(now()->startOfSecond());
        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => $type === DNS_A ? [['ip' => '93.184.216.34']] : []);
        Http::preventStrayRequests();
        $team = Team::factory()->create();
        $this->heartbeat = Heartbeat::factory()->for($team)->create([
            'name' => 'synthetic-private-project-secret', 'last_ping_at' => now()->subMinutes(5),
            'expected_period_minutes' => 1, 'grace_minutes' => 0,
            'token_hash' => Heartbeat::hashToken('synthetic-heartbeat-token'),
        ]);
        $this->channel = NotificationChannel::factory()->ntfy(oncall: true)->for($team)->create([
            'settings' => ['server' => 'https://example.com', 'topic' => 'synthetic-oncall', 'token' => 'synthetic-ntfy-token', 'oncall' => true],
        ]);
        config(['monitoring.cervyn_oncall.heartbeat_id' => $this->heartbeat->id,
            'monitoring.cervyn_oncall.channel_id' => $this->channel->id]);
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        $this->travelBack();
        parent::tearDown();
    }

    private function raise(): void
    {
        $this->artisan('heartbeats:check')->assertExitCode(0);
    }

    private function dispatch(): int
    {
        return app(HeartbeatOnCallService::class)->dispatch();
    }

    private function receipt(string $id = 'fixture000001'): array
    {
        return ['id' => $id, 'event' => 'message', 'topic' => 'synthetic-oncall'];
    }

    public function test_missed_rejected_resumed_deduplicated_ping_and_rearmed_with_exact_client_contract(): void
    {
        $this->raise();
        Http::fakeSequence()->push(['error' => 'rejected'], 429)->push($this->receipt())->push($this->receipt('fixture000002'));
        $this->assertSame(0, $this->dispatch());
        $this->assertDatabaseHas('heartbeat_oncall_deliveries', ['status' => 'pending', 'attempts' => 1]);
        $this->assertSame(0, $this->dispatch());
        Http::assertSentCount(1);
        $this->travel(61)->seconds();
        // A new worker/service instance resumes the persisted rejected attempt.
        $this->assertSame(1, (new HeartbeatOnCallService)->dispatch());
        $this->assertSame(0, $this->dispatch());
        $this->raise();
        $this->assertSame(0, $this->dispatch());
        Http::assertSentCount(2);
        $this->assertDatabaseHas('heartbeat_oncall_deliveries', ['status' => 'sent', 'attempts' => 2, 'remote_message_id' => 'fixture000001']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://example.com/'
            && $request['title'] === 'Cervyn injoignable' && $request['priority'] === 5
            && $request->hasHeader('Authorization', 'Bearer synthetic-ntfy-token')
            && ! str_contains($request->body(), 'synthetic-private-project-secret')
            && ! str_contains($request->body(), 'synthetic-heartbeat-token')
            && ! isset($request['click']));

        $response = $this->call('POST', 'https://example.com/api/heartbeat', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer synthetic-heartbeat-token'], '');
        $response->assertOk()->assertJsonStructure(['status', 'name', 'recovered', 'next_due_at']);
        $this->assertSame(['status', 'name', 'recovered', 'next_due_at'], array_keys($response->json()));
        $this->assertSame('ok', $response->json('status'));
        $this->assertTrue($response->json('recovered'));
        $this->assertNotFalse(strtotime($response->json('next_due_at')));
        $this->assertSame(0, $this->dispatch());
        Http::assertSentCount(2);
        $this->travel(3)->minutes();
        $this->raise();
        $this->assertSame(1, $this->dispatch());
        Http::assertSentCount(3);
        $this->assertSame(2, HeartbeatOnCallDelivery::where('status', 'sent')->count());
    }

    public function test_ping_cancels_pending_rejection_and_does_not_replay_the_old_episode(): void
    {
        $this->raise();
        Http::fake(['*' => Http::response('rejected', 429)]);
        $this->dispatch();
        $this->call('POST', 'https://example.com/api/heartbeat', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer synthetic-heartbeat-token'], '')->assertOk();
        $this->travel(61)->seconds();
        $this->assertSame(0, $this->dispatch());
        $this->assertDatabaseHas('heartbeat_oncall_deliveries', ['status' => 'cancelled']);
        Http::assertSentCount(1);
    }

    public function test_interrupted_sending_becomes_uncertain_without_reposting(): void
    {
        $this->raise();
        $insight = Insight::withoutGlobalScopes()->where('type', InsightType::HEARTBEAT_MISSED->value)->firstOrFail();
        HeartbeatOnCallDelivery::create(['team_id' => $this->heartbeat->team_id, 'heartbeat_id' => $this->heartbeat->id,
            'insight_id' => $insight->id, 'notification_channel_id' => $this->channel->id,
            'status' => 'sending', 'attempts' => 1, 'started_at' => now()->subMinutes(3)]);
        Http::fake();
        $this->assertSame(0, $this->dispatch());
        $this->assertSame(0, (new HeartbeatOnCallService)->dispatch());
        $this->assertDatabaseHas('heartbeat_oncall_deliveries', ['status' => 'uncertain', 'error_code' => 'interrupted']);
        Http::assertNothingSent();
    }

    public function test_ambiguous_5xx_acknowledgement_does_not_trigger_a_duplicate_on_restart(): void
    {
        $this->raise();
        Http::fake(['*' => Http::response('ambiguous', 503)]);
        $this->dispatch();
        $this->travel(3)->minutes();
        $this->assertSame(0, (new HeartbeatOnCallService)->dispatch());
        $this->assertDatabaseHas('heartbeat_oncall_deliveries', ['status' => 'uncertain', 'error_code' => 'outcome_unknown']);
        Http::assertSentCount(1);
    }

    public function test_redirect_is_not_followed_or_counted_as_confirmed(): void
    {
        $this->raise();
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://example.com/other'])]);
        $this->assertSame(0, $this->dispatch());
        $this->assertDatabaseHas('heartbeat_oncall_deliveries', ['status' => 'uncertain']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://example.com/');
    }

    public function test_success_without_a_matching_receipt_is_uncertain(): void
    {
        $this->raise();
        Http::fake(['*' => Http::response(['id' => 'fixture000001', 'event' => 'message', 'topic' => 'different'], 200)]);
        $this->assertSame(0, $this->dispatch());
        $this->assertDatabaseHas('heartbeat_oncall_deliveries', ['status' => 'uncertain']);
    }

    public function test_explicit_route_does_not_leak_to_other_teams_channels_or_heartbeats(): void
    {
        $foreign = NotificationChannel::factory()->ntfy(oncall: true)->create();
        config(['monitoring.cervyn_oncall.channel_id' => $foreign->id]);
        $this->raise();
        Http::fake();
        $this->assertSame(0, $this->dispatch());
        Http::assertNothingSent();
        config(['monitoring.cervyn_oncall.channel_id' => $this->channel->id]);
        $this->heartbeat->update(['is_active' => false]);
        $this->assertSame(0, $this->dispatch());
        $this->assertDatabaseCount('heartbeat_oncall_deliveries', 0);
    }

    public function test_disabled_binding_and_non_oncall_channel_do_not_publish(): void
    {
        $this->raise();
        Http::fake();
        config(['monitoring.cervyn_oncall.heartbeat_id' => null]);
        $this->assertSame(0, $this->dispatch());
        config(['monitoring.cervyn_oncall.heartbeat_id' => $this->heartbeat->id]);
        $this->channel->update(['settings' => ['topic' => 'synthetic-oncall', 'oncall' => false]]);
        $this->assertSame(0, $this->dispatch());
        Http::assertNothingSent();
    }

    public function test_job_uses_existing_monitors_queue(): void
    {
        $this->assertSame('monitors', (new DispatchHeartbeatOnCall)->queue);
    }
}
