<?php

namespace App\Http\Requests\Concerns;

/**
 * Shared validation for the per-server alert threshold overrides stored under
 * servers.settings.thresholds. Every key is optional (empty = inherit the
 * config default); when both warning and critical of a pair are given,
 * warning must stay strictly below critical.
 */
trait ValidatesServerThresholds
{
    /**
     * @return array<string, array<int, mixed>>
     */
    protected function thresholdRules(): array
    {
        $rules = [
            'settings' => ['nullable', 'array'],
            'settings.thresholds' => ['nullable', 'array'],
            'settings.thresholds.cpu_sustained_points' => ['nullable', 'integer', 'min:1', 'max:20'],
            'settings.thresholds.load_cores' => ['nullable', 'integer', 'min:1', 'max:1024'],
            'settings.thresholds.*' => ['nullable', 'numeric'],
        ];

        foreach (['disk', 'ram', 'cpu'] as $metric) {
            $rules["settings.thresholds.{$metric}_warning"] = ['nullable', 'numeric', 'min:1', 'max:100', $this->belowCritical($metric)];
            $rules["settings.thresholds.{$metric}_critical"] = ['nullable', 'numeric', 'min:1', 'max:100'];
        }

        $rules['settings.thresholds.load_warning'] = ['nullable', 'numeric', 'min:0.1', 'max:10', $this->belowCritical('load')];
        $rules['settings.thresholds.load_critical'] = ['nullable', 'numeric', 'min:0.1', 'max:10'];

        return $rules;
    }

    private function belowCritical(string $metric): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($metric): void {
            $critical = $this->input("settings.thresholds.{$metric}_critical");

            if (is_numeric($value) && is_numeric($critical) && (float) $value >= (float) $critical) {
                $fail("The {$metric} warning threshold must be lower than the {$metric} critical threshold.");
            }
        };
    }
}
