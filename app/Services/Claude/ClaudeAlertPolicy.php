<?php

namespace App\Services\Claude;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;

/**
 * Decides which events are urgent enough to launch a Claude routine. Everything else
 * stays in the daily report.
 */
class ClaudeAlertPolicy
{
    /** @var list<InsightType> */
    private const URGENT_INSIGHT_TYPES = [
        InsightType::SERVER_HEALTH,
        InsightType::HEARTBEAT_MISSED,
        InsightType::HEARTBEAT_FAILED,
    ];

    public static function isUrgentMonitorEvent(string $event): bool
    {
        return $event === 'down';
    }

    /**
     * @param  string  $kind  alert|reminder|recovery; a recovery never launches a session, a
     *                        reminder does (the problem is still open and critical)
     */
    public static function isUrgentInsight(Insight $insight, string $kind): bool
    {
        return in_array($kind, ['alert', 'reminder'], true)
            && $insight->severity === InsightSeverity::CRITICAL
            && in_array($insight->type, self::URGENT_INSIGHT_TYPES, true);
    }
}
