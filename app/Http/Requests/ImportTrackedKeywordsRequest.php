<?php

namespace App\Http\Requests;

use App\Models\Site;
use App\Models\TrackedKeyword;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportTrackedKeywordsRequest extends FormRequest
{
    public function trackedSite(): Site
    {
        // Resolve before the policy check so a foreign team's site returns 403.
        return Site::withoutGlobalScope('team')->findOrFail((string) $this->route('site'));
    }

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->tokenCan('keywords:write') && $user->can('update', $this->trackedSite());
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $site = $this->trackedSite();
        $domains = array_map('strtolower', array_filter(array_merge(
            [$site->primary_domain, $site->resolvedPrimaryDomain()], $site->domains ?? [],
        )));

        return [
            'source' => ['required', 'string', Rule::in(['seedr', 'manual'])],
            'keywords' => ['required', 'array', 'min:1', 'max:1000'],
            'keywords.*' => ['required', 'array:keyword,market,target_url,is_target'],
            'keywords.*.keyword' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && TrackedKeyword::matchKey($value) === '') {
                    $fail('The keyword must contain text.');
                }
            }],
            'keywords.*.market' => ['required', 'string', Rule::in(array_keys(config('monitoring.keyword_serp.markets', [])))],
            'keywords.*.is_target' => ['sometimes', 'boolean'],
            'keywords.*.target_url' => ['nullable', 'string', 'max:2048', 'url:https', function (string $attribute, mixed $value, Closure $fail) use ($domains): void {
                if (is_string($value) && ! in_array(strtolower((string) parse_url($value, PHP_URL_HOST)), $domains, true)) {
                    $fail('The target URL must belong to a site domain.');
                }
            }],
        ];
    }
}
