<?php

namespace App\Http\Requests;

use App\Models\Site;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSiteSeoBriefRequest extends FormRequest
{
    public function briefSite(): Site
    {
        return Site::withoutGlobalScope('team')->findOrFail((string) $this->route('site'));
    }

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->tokenCan('seo:write') && $user->can('update', $this->briefSite());
    }

    protected function prepareForValidation(): void
    {
        // Preserve JSON Markdown verbatim despite the global string middleware.
        if ($this->isJson()) {
            $body = json_decode($this->getContent(), true);
            if (is_array($body) && array_key_exists('notes_markdown', $body)) {
                $this->merge(['notes_markdown' => $body['notes_markdown']]);
            }
        }
    }

    public function rules(): array
    {
        return self::briefRules();
    }

    public function attributes(): array
    {
        return self::briefAttributes();
    }

    public static function briefAttributes(): array
    {
        return [
            'audience' => 'audience',
            'money_pages' => 'money pages',
            'money_pages.*' => 'money page',
            'money_pages.*.url' => 'money page URL',
            'money_pages.*.note' => 'money page note',
            'focus_topics' => 'focus topics',
            'focus_topics.*' => 'focus topic',
            'known_competitors' => 'competitors',
            'known_competitors.*' => 'competitor',
            'known_competitors.*.domain' => 'competitor domain',
            'known_competitors.*.note' => 'competitor note',
            'notes_markdown' => 'notes',
            'business_name' => 'business name',
            'brand_terms' => 'brand terms',
            'brand_terms.*' => 'brand term',
            'keyword_seeding' => 'keyword seeding',
        ];
    }

    public static function briefRules(): array
    {
        return [
            'audience' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'money_pages' => ['sometimes', 'nullable', 'array', 'list', 'max:100'],
            'money_pages.*' => ['required', 'array:url,note'],
            'money_pages.*.url' => ['required', 'string', 'url:http,https', 'max:2048'],
            'money_pages.*.note' => ['nullable', 'string', 'max:500'],
            'focus_topics' => ['sometimes', 'nullable', 'array', 'list', 'max:50'],
            'focus_topics.*' => ['required', 'string', 'max:120'],
            'known_competitors' => ['sometimes', 'nullable', 'array', 'list', 'max:100'],
            'known_competitors.*' => ['required', 'array:domain,note'],
            'known_competitors.*.domain' => ['required', 'string', 'max:253', 'regex:/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,63}$/i'],
            'known_competitors.*.note' => ['nullable', 'string', 'max:500'],
            'notes_markdown' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'business_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'brand_terms' => ['sometimes', 'nullable', 'array', 'list', 'max:20'],
            'brand_terms.*' => ['required', 'string', 'max:100'],
            'keyword_seeding' => ['sometimes', 'boolean'],
        ];
    }
}
