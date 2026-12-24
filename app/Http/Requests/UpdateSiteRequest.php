<?php

namespace App\Http\Requests;

use App\Enums\ReportFrequency;
use App\Enums\SiteTrackingStatus;
use App\Models\Site;
use App\Rules\NotTrackedByAnotherTeam;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSiteRequest extends FormRequest
{
    public function authorize(): bool
    {
        $site = $this->route('site');

        if (! $this->user() || ! $site instanceof \App\Models\Site) {
            return false;
        }

        return $this->user()->team_id === $site->team_id;
    }

    public function rules(): array
    {
        /** @var \App\Models\Site $site */
        $site = $this->route('site');

        $notTracked = new NotTrackedByAnotherTeam($this->user(), $site);

        return [
            'alias' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('sites', 'alias')
                    ->where('team_id', $this->user()->team_id)
                    ->ignore($site->id),
            ],
            'organization' => ['nullable', 'string', 'max:255'],
            'primary_domain' => ['sometimes', 'required', 'string', 'max:255', $notTracked],
            'domains' => ['sometimes', 'required', 'array', 'min:1'],
            'domains.*' => ['string', 'max:255', $notTracked],
            'locales' => ['nullable', 'array'],
            'locales.*' => ['string', 'max:10'],
            'primary_locale' => ['nullable', 'string', 'max:10'],
            'type' => ['sometimes', 'required', 'string', Rule::in(['laravel', 'wordpress', 'static', 'compose'])],
            'health_endpoint' => ['nullable', 'string', 'max:2048'],
            'gsc_property' => ['nullable', 'string', 'max:255', $notTracked],
            'bing_url' => ['nullable', 'string', 'max:2048', $notTracked],
            'ga4_property' => ['nullable', 'string', 'max:255', $notTracked],
            'sitemap_path' => ['nullable', 'string', 'max:2048'],
            'sitemap_locale_pattern' => ['nullable', 'string', 'max:255'],
            'key_pages' => ['nullable', 'array'],
            'key_pages.*' => ['string', 'max:2048'],
            'ad_networks' => ['nullable', 'array'],
            'ad_networks.*' => ['string', 'max:255'],
            'merchant_domains' => ['nullable', 'array'],
            'merchant_domains.*' => ['string', 'max:255'],
            'amazon_tag' => ['nullable', 'string', 'max:255', $this->amazonTagsRule()],
            'dokploy_app_id' => ['nullable', 'string', 'max:255'],
            'dokploy_resource_type' => [
                'nullable',
                'string',
                Rule::in(['application', 'compose']),
            ],
            'is_active' => ['boolean'],
            'tracking_status' => ['nullable', 'string', Rule::enum(SiteTrackingStatus::class)],
            'tracking_reason' => ['nullable', 'string', 'max:255'],
            'domain_auto_renew' => ['boolean'],
            'seo_alert_min_impressions' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'seo_alert_min_users' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'report_frequency' => ['sometimes', 'string', Rule::in(array_column(ReportFrequency::cases(), 'value'))],
            'report_recipients' => ['nullable', 'array'],
            'report_recipients.*' => ['email', 'max:255'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [(new NotTrackedByAnotherTeam($this->user(), $this->route('site')))->checkResolvedDomain(...)];
    }

    /** One or several comma-separated Amazon tags, each shaped like a tag. */
    private function amazonTagsRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            foreach ((new Site(['amazon_tag' => $value]))->amazonTags() as $tag) {
                if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9-]*$/', $tag)) {
                    $fail('Each Amazon tag must contain only letters, digits and hyphens; separate several tags with commas.');

                    return;
                }
            }
        };
    }
}
