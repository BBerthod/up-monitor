<?php

namespace Tests\Feature\Services;

use App\Enums\ChannelType;
use App\Enums\KpiRegressionSeverity;
use App\Enums\KpiSource;
use App\Models\BusinessKpiIncident;
use App\Models\NotificationChannel;
use App\Models\Site;
use App\Models\Team;
use App\Services\KpiRegressionDetector;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

/**
 * A webhook channel wakes an agent on the other side, one run per alert:
 * minor KPI regressions stay out of webhooks, major ones still go there.
 */
class KpiRegressionWebhookSeverityTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $notifiedTypes = [];

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->team = Team::factory()->create();
        Site::factory()->for($this->team)->create([
            'primary_domain' => 'owned.example.com',
            'domains' => ['owned.example.com'],
        ]);
        NotificationChannel::factory()->for($this->team)->webhook()->create(['is_active' => true]);
        NotificationChannel::factory()->for($this->team)->slack()->create(['is_active' => true]);

        $mock = Mockery::mock(NotificationService::class);
        $mock->shouldReceive('notifyBusinessKpi')
            ->andReturnUsing(function (NotificationChannel $channel): void {
                $this->notifiedTypes[] = $channel->type->value;
            });
        $this->app->instance(NotificationService::class, $mock);
    }

    private function notify(KpiRegressionSeverity $severity): BusinessKpiIncident
    {
        $incident = BusinessKpiIncident::create([
            'site' => 'owned.example.com',
            // Not TTFB: TTFB alerts reach webhooks grouped per wave (TtfbWebhookDigestTest).
            'source' => KpiSource::GSC->value,
            'metric' => 'clicks_28d',
            'severity' => $severity->value,
            'baseline_value' => 1000,
            'current_value' => 500,
            'delta_pct' => -50,
            'detected_at' => now(),
        ]);

        $method = new ReflectionMethod(KpiRegressionDetector::class, 'sendIncidentNotification');
        $method->invoke(app(KpiRegressionDetector::class), $incident, $this->team->id);

        return $incident;
    }

    public function test_a_minor_regression_skips_webhook_channels(): void
    {
        $incident = $this->notify(KpiRegressionSeverity::MINOR);

        $this->assertSame([ChannelType::SLACK->value], $this->notifiedTypes);
        $this->assertNotNull($incident->fresh()->notification_sent_at);
    }

    public function test_a_major_regression_still_reaches_webhook_channels(): void
    {
        $this->notify(KpiRegressionSeverity::MAJOR);

        $this->assertEqualsCanonicalizing(
            [ChannelType::WEBHOOK->value, ChannelType::SLACK->value],
            $this->notifiedTypes,
        );
    }

    public function test_minor_regressions_reach_webhooks_when_config_allows_it(): void
    {
        config(['monitoring.kpi.minor_alerts_to_webhooks' => true]);

        $this->notify(KpiRegressionSeverity::MINOR);

        $this->assertEqualsCanonicalizing(
            [ChannelType::WEBHOOK->value, ChannelType::SLACK->value],
            $this->notifiedTypes,
        );
    }

    public function test_a_minor_regression_with_only_a_webhook_channel_notifies_nobody(): void
    {
        NotificationChannel::withoutGlobalScopes()->where('type', ChannelType::SLACK->value)->delete();

        $incident = $this->notify(KpiRegressionSeverity::MINOR);

        $this->assertSame([], $this->notifiedTypes);
        $this->assertNull($incident->fresh()->notification_sent_at);
    }
}
