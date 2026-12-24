<?php

namespace Tests\Feature\Jobs;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Jobs\Notifications\SendInsightAlert;
use App\Mail\InsightAlertMail;
use App\Models\Insight;
use App\Models\NotificationChannel;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SendInsightAlertKindTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::fake();
    }

    private function insight(Team $team): Insight
    {
        return Insight::factory()->create([
            'team_id' => $team->id,
            'type' => InsightType::SERVER_HEALTH,
            'severity' => InsightSeverity::CRITICAL,
            'title' => 'Server CPU overloaded',
            'payload' => [],
            'acknowledged_at' => now(),
        ]);
    }

    public function test_legacy_serialized_job_defaults_to_alert(): void
    {
        // Old queue payloads have no kind property. It must have a class default,
        // since unserialization does not invoke the job's constructor.
        $class = SendInsightAlert::class;
        $job = unserialize(sprintf('O:%d:"%s":0:{}', strlen($class), $class));

        $this->assertSame('alert', $job->kind);
    }

    public static function kinds(): array
    {
        return [['alert'], ['reminder'], ['recovery']];
    }

    #[DataProvider('kinds')]
    public function test_webhook_distinguishes_event_kinds(string $kind): void
    {
        $team = Team::factory()->create();
        $channel = NotificationChannel::factory()->webhook()->create(['team_id' => $team->id]);
        $insight = $this->insight($team);

        (new SendInsightAlert($channel, $insight, 'Server status update', $kind))->handle();

        Http::assertSent(function ($request) use ($insight, $kind) {
            $data = $request->data();
            $this->assertSame('insight.'.$kind, $data['event']);
            $this->assertSame($kind === 'recovery' ? 'resolved' : 'critical', $data['insight']['severity']);
            if ($kind === 'recovery') {
                $this->assertSame($insight->acknowledged_at->toIso8601String(), $data['insight']['acknowledged_at']);
                $this->assertArrayNotHasKey('fix_url', $data['insight']);
            } else {
                $this->assertSame(route('insights.fix', $insight), $data['insight']['fix_url']);
                $this->assertArrayNotHasKey('acknowledged_at', $data['insight']);
            }

            return true;
        });
    }

    public function test_telegram_recovery_is_resolved_without_critical_or_fix_link(): void
    {
        $team = Team::factory()->create();
        $channel = NotificationChannel::factory()->telegram()->create(['team_id' => $team->id]);

        (new SendInsightAlert($channel, $this->insight($team), 'Server back to normal', 'recovery'))->handle();

        Http::assertSent(function ($request) {
            $text = $request->data()['text'];
            $this->assertStringContainsString('✅', $text);
            $this->assertStringContainsString('Résolu', $text);
            $this->assertStringNotContainsString('Critical', $text);
            $this->assertStringNotContainsString('Fix with Claude', $text);
            $this->assertStringNotContainsString('<a ', $text);

            return true;
        });
    }

    public static function coloredChannels(): array
    {
        return [['slack'], ['discord']];
    }

    #[DataProvider('coloredChannels')]
    public function test_recovery_uses_green_without_fix_link_on_colored_channels(string $type): void
    {
        $team = Team::factory()->create();
        $channel = NotificationChannel::factory()->{$type}()->create(['team_id' => $team->id]);

        (new SendInsightAlert($channel, $this->insight($team), 'Server back to normal', 'recovery'))->handle();

        Http::assertSent(function ($request) use ($type) {
            $data = $request->data();
            $color = $type === 'slack' ? $data['attachments'][0]['color'] : $data['embeds'][0]['color'];
            $this->assertSame($type === 'slack' ? '#16a34a' : hexdec('16a34a'), $color);
            $text = json_encode($data, JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('Résolu', $text);
            $this->assertStringNotContainsString('Critical', $text);
            $this->assertStringNotContainsString('Fix with Claude', $text);
            $this->assertStringNotContainsString('/fix', $text);

            return true;
        });
    }

    public function test_email_recovery_is_resolved_without_fix_link(): void
    {
        Mail::fake();
        $team = Team::factory()->create();
        $channel = NotificationChannel::factory()->create(['team_id' => $team->id]);

        (new SendInsightAlert($channel, $this->insight($team), 'Server back to normal', 'recovery'))->handle();

        Mail::assertSent(InsightAlertMail::class, function (InsightAlertMail $mail) {
            $mail->assertSeeInHtml('Résolu');
            $mail->assertDontSeeInHtml('Critical');
            $mail->assertDontSeeInHtml('Fix with Claude');

            return true;
        });
    }
}
