<?php

namespace Tests\Unit\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Services\Claude\ClaudeAlertPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClaudeAlertPolicyTest extends TestCase
{
    private function insight(InsightType $type, InsightSeverity $severity): Insight
    {
        return (new Insight)->forceFill(['type' => $type, 'severity' => $severity]);
    }

    public function test_only_down_is_an_urgent_monitor_event(): void
    {
        $this->assertTrue(ClaudeAlertPolicy::isUrgentMonitorEvent('down'));

        foreach (['up', 'flapping', 'stable'] as $event) {
            $this->assertFalse(ClaudeAlertPolicy::isUrgentMonitorEvent($event), $event);
        }
    }

    #[DataProvider('insightCases')]
    public function test_insight_urgency(InsightType $type, InsightSeverity $severity, string $kind, bool $expected): void
    {
        $this->assertSame(
            $expected,
            ClaudeAlertPolicy::isUrgentInsight($this->insight($type, $severity), $kind),
        );
    }

    /**
     * @return array<string, array{InsightType, InsightSeverity, string, bool}>
     */
    public static function insightCases(): array
    {
        return [
            'critical server health alert' => [InsightType::SERVER_HEALTH, InsightSeverity::CRITICAL, 'alert', true],
            'critical heartbeat alert' => [InsightType::HEARTBEAT_MISSED, InsightSeverity::CRITICAL, 'alert', true],
            'critical server health reminder' => [InsightType::SERVER_HEALTH, InsightSeverity::CRITICAL, 'reminder', true],
            'critical heartbeat reminder' => [InsightType::HEARTBEAT_MISSED, InsightSeverity::CRITICAL, 'reminder', true],
            'warning reminder' => [InsightType::SERVER_HEALTH, InsightSeverity::WARNING, 'reminder', false],
            'recovery' => [InsightType::SERVER_HEALTH, InsightSeverity::CRITICAL, 'recovery', false],
            'warning server health' => [InsightType::SERVER_HEALTH, InsightSeverity::WARNING, 'alert', false],
            'warning heartbeat' => [InsightType::HEARTBEAT_MISSED, InsightSeverity::WARNING, 'alert', false],
            'critical striking distance' => [InsightType::STRIKING_DISTANCE, InsightSeverity::CRITICAL, 'alert', false],
        ];
    }
}
