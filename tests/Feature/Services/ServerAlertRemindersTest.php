<?php

namespace Tests\Feature\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Jobs\Notifications\SendInsightAlert;
use App\Models\Insight;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Services\SeoAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServerAlertRemindersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Queue::fake();
        config(['monitoring.server_alerts.reminder_hours' => 6]);
    }

    private function makeInsight(array $attributes = []): Insight
    {
        $team = Team::factory()->create();
        NotificationChannel::factory()->slack()->create(['team_id' => $team->id, 'is_active' => true]);

        return Insight::factory()->create(array_merge([
            'team_id' => $team->id,
            'site' => 'example.com',
            'type' => InsightType::SERVER_HEALTH,
            'severity' => InsightSeverity::CRITICAL,
            'title' => 'Server example: CPU sustained at 100.0%',
            'detected_at' => now()->subDays(2)->subHours(3),
            'notified_at' => now(),
            'acknowledged_at' => null,
        ], $attributes));
    }

    public static function infrastructureTypes(): array
    {
        return [
            'server' => [InsightType::SERVER_HEALTH],
            'heartbeat' => [InsightType::HEARTBEAT_MISSED],
        ];
    }

    #[DataProvider('infrastructureTypes')]
    public function test_reminder_is_sent_at_interval_and_restarts_cadence(InsightType $type): void
    {
        $insight = $this->makeInsight(['type' => $type]);
        $service = app(SeoAlertService::class);

        $this->travel(359)->minutes();
        $this->assertSame(0, $service->dispatchForTeam($insight->team));
        Queue::assertNotPushed(SendInsightAlert::class);

        $this->travel(1)->minutes();
        $this->assertSame(1, $service->dispatchForTeam($insight->team));
        Queue::assertPushed(SendInsightAlert::class, fn ($job) => $job->kind === 'reminder'
            && $job->titleOverride === '[En cours depuis 2 j 9 h] Server example: CPU sustained at 100.0%'
        );
        $this->assertTrue($insight->fresh()->notified_at->equalTo(now()));
        $this->assertSame($insight->title, $insight->fresh()->title);

        $this->assertSame(0, $service->dispatchForTeam($insight->team));
        $this->travel(6)->hours();
        $this->assertSame(1, $service->dispatchForTeam($insight->team));
        Queue::assertPushed(SendInsightAlert::class, 2);
    }

    public function test_interval_uses_configured_hours(): void
    {
        config(['monitoring.server_alerts.reminder_hours' => 12]);
        $insight = $this->makeInsight(['notified_at' => now()->subHours(6)]);
        $service = app(SeoAlertService::class);

        $this->assertSame(0, $service->dispatchForTeam($insight->team));
        $this->travel(6)->hours();
        $this->assertSame(1, $service->dispatchForTeam($insight->team));
        Queue::assertPushed(SendInsightAlert::class, 1);
    }

    public static function excludedReminders(): array
    {
        return [
            'resolved' => [['acknowledged_at' => '2026-01-01 00:00:00']],
            'warning' => [['severity' => InsightSeverity::WARNING]],
            'snoozed' => [['snoozed_until' => '2099-01-01 00:00:00']],
            'SEO notify once' => [['type' => InsightType::TRAFFIC_CHANGE]],
        ];
    }

    #[DataProvider('excludedReminders')]
    public function test_ineligible_insights_do_not_get_reminders(array $attributes): void
    {
        $insight = $this->makeInsight(array_merge(['notified_at' => now()->subDay()], $attributes));

        $this->assertSame(0, app(SeoAlertService::class)->dispatchForTeam($insight->team));
        Queue::assertNotPushed(SendInsightAlert::class);
    }

    public function test_zero_disables_reminders_but_preserves_initial_alerts(): void
    {
        config(['monitoring.server_alerts.reminder_hours' => 0]);
        $insight = $this->makeInsight(['notified_at' => now()->subDay()]);
        $service = app(SeoAlertService::class);

        $this->assertSame(0, $service->dispatchForTeam($insight->team));
        Queue::assertNotPushed(SendInsightAlert::class);

        $insight->update(['notified_at' => null]);
        $this->assertSame(1, $service->dispatchForTeam($insight->team));
        Queue::assertPushed(SendInsightAlert::class, fn ($job) => $job->titleOverride === null);
    }

    public function test_type_filter_still_applies_to_due_reminders(): void
    {
        $insight = $this->makeInsight(['notified_at' => now()->subDay()]);

        $this->assertSame(0, app(SeoAlertService::class)->dispatchForTeam(
            $insight->team, [InsightType::HEARTBEAT_MISSED->value],
        ));
        Queue::assertNotPushed(SendInsightAlert::class);
    }
}
