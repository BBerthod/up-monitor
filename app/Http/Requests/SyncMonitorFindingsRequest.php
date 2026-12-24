<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SyncMonitorFindingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        // InsightPolicy has no create() method; auth:sanctum middleware handles auth.
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'run_id' => ['required', 'string', 'max:64'],
            'sites' => ['required', 'array', 'min:1', 'max:200'],
            'sites.*' => ['required', 'array'],
            'sites.*.alias' => ['required', 'string', 'max:100', 'distinct'],
            'sites.*.domain' => ['nullable', 'string', 'max:255'],
            'findings' => ['present', 'array', 'max:2000'],
            'findings.*' => ['required', 'array'],
            'findings.*.site_alias' => ['required', 'string', Rule::in($this->siteAliases())],
            'findings.*.key' => ['required', 'string', 'max:150'],
            'findings.*.code' => ['required', 'string', 'max:100'],
            'findings.*.severity' => ['required', 'string', Rule::in(['INFO', 'WARN', 'HIGH', 'CRIT'])],
            'findings.*.message' => ['required', 'string', 'max:500'],
            'findings.*.target' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Aliases declared in `sites`: a finding may only belong to a site of the run,
     * since only those sites have their missing findings resolved.
     *
     * @return list<string>
     */
    private function siteAliases(): array
    {
        $sites = $this->input('sites');

        if (! is_array($sites)) {
            return [];
        }

        return collect($sites)
            ->map(fn ($site) => is_array($site) ? ($site['alias'] ?? null) : null)
            ->filter(fn ($alias): bool => is_string($alias))
            ->values()
            ->all();
    }
}
