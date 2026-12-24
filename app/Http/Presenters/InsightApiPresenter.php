<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Models\Insight;

/** The JSON shape of an insight in the API. */
class InsightApiPresenter
{
    /** @return array<string, mixed> */
    public static function present(Insight $insight): array
    {
        return [
            'id' => $insight->id,
            'type' => $insight->type instanceof \BackedEnum ? $insight->type->value : $insight->type,
            'severity' => $insight->severity instanceof \BackedEnum ? $insight->severity->value : $insight->severity,
            'title' => $insight->title,
            'site' => $insight->site,
            'site_id' => $insight->site_id,
            'monitor_id' => $insight->monitor_id,
            'server_id' => $insight->server_id,
            'source' => $insight->source,
            'impact_score' => $insight->impact_score !== null ? (float) $insight->impact_score : null,
            'payload' => $insight->payload,
            'detected_at' => $insight->detected_at?->toIso8601String(),
            'acknowledged_at' => $insight->acknowledged_at?->toIso8601String(),
            'snoozed_until' => $insight->snoozed_until?->toIso8601String(),
        ];
    }
}
