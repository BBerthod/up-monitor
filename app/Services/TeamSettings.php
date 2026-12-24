<?php

namespace App\Services;

use App\Models\Team;

/**
 * Per-team overrides for alerting settings that are otherwise driven by env/config.
 *
 * A value stored in teams.settings wins; a missing or null value falls back to the
 * matching config key (the env default). This class is the single place that maps
 * a setting key to its config path, type and validation rule.
 *
 * Secrets (Vikunja token, Tascinx service key, base URLs) are deliberately NOT
 * listed here: they stay in env and can never be written through this map.
 */
class TeamSettings
{
    /**
     * @var array<string, array{config: string, type: 'int'|'float'|'bool'|'string', rules: list<string>}>
     */
    public const DEFINITIONS = [
        // Notifications
        'deploy_silence_minutes' => ['config' => 'monitoring.deploy_silence_minutes', 'type' => 'int', 'rules' => ['integer', 'between:0,1440']],
        'notification_cooldown_minutes' => ['config' => 'monitoring.notification_cooldown_minutes', 'type' => 'int', 'rules' => ['integer', 'between:0,1440']],
        'server_alert_reminder_hours' => ['config' => 'monitoring.server_alerts.reminder_hours', 'type' => 'int', 'rules' => ['integer', 'between:0,720']],

        // SEO regressions
        'kpi_regression_minor_7d' => ['config' => 'monitoring.kpi_regression_minor_7d', 'type' => 'float', 'rules' => ['numeric', 'between:-100,0']],
        'kpi_regression_major_7d' => ['config' => 'monitoring.kpi_regression_major_7d', 'type' => 'float', 'rules' => ['numeric', 'between:-100,0']],
        'kpi_regression_major_30d' => ['config' => 'monitoring.kpi_regression_major_30d', 'type' => 'float', 'rules' => ['numeric', 'between:-100,0']],
        'what_changed_significance_pct' => ['config' => 'monitoring.what_changed.significance_pct', 'type' => 'float', 'rules' => ['numeric', 'between:1,100']],

        // Performance
        'perf_critical_lcp_ms' => ['config' => 'monitoring.perf_regression.critical_lcp_ms', 'type' => 'float', 'rules' => ['numeric', 'between:1000,60000']],
        'perf_critical_lcp_observed_ms' => ['config' => 'monitoring.perf_regression.critical_lcp_observed_ms', 'type' => 'float', 'rules' => ['numeric', 'between:1000,60000']],

        // Vikunja (non-secret only)
        'vikunja_enabled' => ['config' => 'vikunja.enabled', 'type' => 'bool', 'rules' => ['boolean']],
        'vikunja_fallback_project_id' => ['config' => 'vikunja.fallback_project_id', 'type' => 'int', 'rules' => ['integer', 'min:1']],
        'vikunja_bucket_todo' => ['config' => 'vikunja.buckets.todo', 'type' => 'string', 'rules' => ['string', 'max:100']],
        'vikunja_bucket_in_progress' => ['config' => 'vikunja.buckets.in_progress', 'type' => 'string', 'rules' => ['string', 'max:100']],

        // Tascinx (non-secret only). A team can only switch it off: publishing
        // also needs TASCINX_ENABLED and the key in env (TascinxTaskService::isEnabledFor).
        'tascinx_enabled' => ['config' => 'tascinx.enabled', 'type' => 'bool', 'rules' => ['boolean']],
    ];

    /**
     * Effective value of a setting: the team's override, else the config default.
     *
     * Accepts a team id so callers holding only a foreign key (links, insights)
     * need no extra relation load; the id costs one small query.
     */
    public function get(Team|int|null $team, string $key): int|float|bool|string|null
    {
        $definition = self::DEFINITIONS[$key]
            ?? throw new \InvalidArgumentException("Unknown team setting [{$key}].");

        $override = $this->overrides($team)[$key] ?? null;

        return $this->cast($override ?? config($definition['config']), $definition['type']);
    }

    /**
     * Values currently overridden by the team (key => value), nulls dropped.
     *
     * @return array<string, mixed>
     */
    public function overrides(Team|int|null $team): array
    {
        if ($team === null) {
            return [];
        }

        $settings = $team instanceof Team
            ? $team->settings
            : Team::query()->whereKey($team)->value('settings');

        if (is_string($settings)) {
            $settings = json_decode($settings, true);
        }

        return array_filter(
            array_intersect_key(is_array($settings) ? $settings : [], self::DEFINITIONS),
            fn (mixed $value): bool => $value !== null,
        );
    }

    /**
     * The config default of every setting (key => value), for form placeholders.
     *
     * @return array<string, int|float|bool|string|null>
     */
    public function defaults(): array
    {
        $defaults = [];
        foreach (self::DEFINITIONS as $key => $definition) {
            $defaults[$key] = $this->cast(config($definition['config']), $definition['type']);
        }

        return $defaults;
    }

    /**
     * Validation rules for every key: nullable, so an empty field clears the override.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        $rules = [];
        foreach (self::DEFINITIONS as $key => $definition) {
            $rules[$key] = ['nullable', ...$definition['rules']];
        }

        return $rules;
    }

    /**
     * Persist validated overrides; null values are dropped so the default applies.
     *
     * @param  array<string, mixed>  $values
     */
    public function update(Team $team, array $values): void
    {
        $values = array_filter(
            array_intersect_key($values, self::DEFINITIONS),
            fn (mixed $value): bool => $value !== null && $value !== '',
        );

        $team->update(['settings' => $values === [] ? null : $values]);
    }

    private function cast(mixed $value, string $type): int|float|bool|string|null
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            default => (string) $value,
        };
    }
}
