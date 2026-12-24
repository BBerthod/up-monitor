<?php

namespace App\Http\Requests;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInsightRequest extends FormRequest
{
    /**
     * Raised by Up alone. Its alert guards recognise these rows by an id kept in
     * the payload, so a pushed one could stand in for the row of another team.
     */
    private const INTERNAL_TYPES = [
        InsightType::SERVER_HEALTH,
        InsightType::CONTAINER_HEALTH,
        InsightType::HEARTBEAT_MISSED,
        InsightType::HEARTBEAT_FAILED,
        InsightType::WARMING_DISABLED,
        InsightType::VIKUNJA_UNMAPPED_SITE,
    ];

    public function authorize(): bool
    {
        // InsightPolicy has no create() method; auth:sanctum middleware handles auth.
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(InsightType::class)->except(self::INTERNAL_TYPES)],
            'severity' => ['required', Rule::enum(InsightSeverity::class)],
            'title' => ['required', 'string', 'max:255'],
            'site' => ['required', 'string', 'max:255'],
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
            'payload' => ['nullable', 'array'],
            // Identifies the "orphan monitors" row of a team (OrphanMonitorDetector).
            'payload.marker' => ['prohibited'],
            'impact_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'detected_at' => ['nullable', 'date'],
        ];
    }
}
