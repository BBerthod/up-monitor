<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\ChannelType;
use App\Enums\UserRole;
use App\Mail\SelfCheckAlertMail;
use App\Models\MonitorCheck;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Models\User;
use App\Support\UrlSafetyValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * When Up itself is ill, its operator is told at once, without the queue that may be
 * the broken part, and at most once an hour for the same problem.
 */
class SelfCheckAlertTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private int $ntfyStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfMinute());
        Queue::fake();
        Mail::fake();
        Cache::flush();
        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => $type === DNS_A
            ? [['ip' => '93.184.216.34']]
            : []);
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => Http::response(
            ['id' => 'abc', 'event' => 'message', 'topic' => $request['topic'] ?? null],
            str_contains($request->url(), 'ntfy') ? $this->ntfyStatus : 200,
        ));

        $this->team = Team::factory()->create();
        User::factory()->create([
            'team_id' => $this->team->id,
            'role' => UserRole::SUPER_ADMIN,
            'email' => 'operator@example.com',
        ]);
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        parent::tearDown();
    }

    public function test_a_stall_is_sent_directly_to_each_channel_of_the_operator(): void
    {
        NotificationChannel::factory()->for($this->team)->ntfy()->create();
        NotificationChannel::factory()->for($this->team)->create([
            'type' => ChannelType::EMAIL,
            'settings' => ['recipients' => ['oncall@example.com']],
        ]);
        foreach (['slack', 'discord'] as $type) {
            NotificationChannel::factory()->for($this->team)->create([
                'type' => $type,
                'settings' => ['webhook_url' => "https://{$type}.example.com/hook"],
            ]);
        }
        NotificationChannel::factory()->for($this->team)->create([
            'type' => ChannelType::WEBHOOK,
            'settings' => ['url' => 'https://hook.example.com', 'secret' => 'example'],
        ]);
        $this->stall();

        $this->runSelfCheck();

        Http::assertSentCount(4);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'ntfy') && str_contains($r['message'], 'STALL'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'slack') && str_contains($r['text'], 'STALL'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'discord') && str_contains($r['content'], 'STALL'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'hook.example')
            && $r->header('X-Up-Signature')[0] === 'sha256='.hash_hmac('sha256', $r->body(), 'example'));
        Mail::assertSent(SelfCheckAlertMail::class, 1);
        Mail::assertSent(SelfCheckAlertMail::class, fn (SelfCheckAlertMail $mail) => $mail->hasTo('oncall@example.com')
            && str_contains($mail->render(), 'STALL'));
        Mail::assertNothingQueued();
        Queue::assertNothingPushed();
    }

    public function test_the_same_problem_is_sent_at_most_once_an_hour(): void
    {
        NotificationChannel::factory()->for($this->team)->ntfy()->create();
        $this->stall();

        for ($minute = 0; $minute < 60; $minute += 5) {
            $this->runSelfCheck();
            $this->travel(5)->minutes();
        }
        Http::assertSentCount(1);

        $this->travel(1)->seconds();
        $this->runSelfCheck();
        Http::assertSentCount(2);
    }

    public function test_a_new_problem_does_not_wait_for_the_first_one(): void
    {
        NotificationChannel::factory()->for($this->team)->ntfy()->create();
        $this->stall();
        $this->runSelfCheck();

        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'redis',
            'queue' => 'monitors',
            'payload' => '{}',
            'exception' => 'boom',
            'failed_at' => now(),
        ]);
        $this->runSelfCheck();

        Http::assertSentCount(2);
        $last = Http::recorded()->last()[0];
        $this->assertStringContainsString('failed permanently', $last['message']);
        $this->assertStringNotContainsString('STALL', $last['message']);
    }

    public function test_the_operator_gets_a_mail_when_no_channel_accepts_the_alert(): void
    {
        NotificationChannel::factory()->for($this->team)->ntfy()->create();
        $this->ntfyStatus = 500;
        $this->stall();

        $this->runSelfCheck();

        Mail::assertSent(SelfCheckAlertMail::class, fn (SelfCheckAlertMail $mail) => $mail->hasTo('operator@example.com'));
    }

    public function test_an_alert_nobody_accepted_is_tried_again_at_the_next_run(): void
    {
        NotificationChannel::factory()->for($this->team)->ntfy()->create();
        $this->ntfyStatus = 500;
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP is down'));
        $this->stall();
        $this->runSelfCheck();

        $this->ntfyStatus = 200;
        $this->travel(5)->minutes();
        $this->runSelfCheck();
        $this->travel(5)->minutes();
        $this->runSelfCheck();

        Http::assertSentCount(2);
    }

    public function test_other_teams_and_inactive_channels_are_not_told(): void
    {
        NotificationChannel::factory()->for(Team::factory()->create())->ntfy()->create();
        NotificationChannel::factory()->for($this->team)->ntfy()->create(['is_active' => false]);
        $this->stall();

        $this->runSelfCheck();

        Http::assertNothingSent();
        Mail::assertSent(SelfCheckAlertMail::class, 1);
    }

    public function test_a_healthy_instance_sends_nothing(): void
    {
        NotificationChannel::factory()->for($this->team)->ntfy()->create();
        MonitorCheck::factory()->create(['checked_at' => now()]);

        $this->artisan('scheduler:health-check')->assertExitCode(0)->run();

        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    private function stall(): void
    {
        MonitorCheck::factory()->create(['checked_at' => now()->subMinutes(45)]);
    }

    private function runSelfCheck(): void
    {
        $this->artisan('scheduler:health-check')->assertExitCode(1)->run();
    }
}
