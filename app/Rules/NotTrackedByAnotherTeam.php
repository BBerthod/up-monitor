<?php

namespace App\Rules;

use App\Models\Site;
use App\Models\User;
use App\Services\KpiCollector;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\Validator;

/**
 * Refuses a domain or a Search Console, Bing or GA4 property that a site of
 * another team already tracks. Those sources are read with one account for the
 * whole instance, so naming a property is enough to receive its data.
 *
 * Hosts are compared across all the columns, whatever the spelling, and a
 * subdomain counts as its parent: a domain property covers both. A super-admin
 * passes, and so does a value the site already holds.
 */
class NotTrackedByAnotherTeam implements ValidationRule
{
    /** @var Collection<int, Site>|null */
    private ?Collection $otherSites = null;

    public function __construct(private readonly User $user, private readonly ?Site $site = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $this->user->isSuperAdmin()) {
            return;
        }

        $field = explode('.', $attribute)[0];

        if ($this->site !== null && in_array($value, (array) $this->site->{$field}, true)) {
            return;
        }

        $taken = $field === 'ga4_property' ? $this->ga4IsTaken($value) : $this->hostIsTaken($field, $value);

        if ($taken) {
            $fail(self::message(':attribute'));
        }
    }

    private function ga4IsTaken(string $value): bool
    {
        $ids = $this->ga4Ids($value);

        return $this->otherSites()->contains(
            fn (Site $site): bool => array_intersect($ids, $this->ga4Ids((string) $site->ga4_property)) !== [],
        );
    }

    /**
     * Every number of the value: the id is sent inside a URL, so "123", "p123",
     * "properties/123" and "123:suffix" all reach the same property.
     *
     * @return list<string>
     */
    private function ga4Ids(string $value): array
    {
        preg_match_all('/\d+/', rawurldecode($value), $matches);

        return $matches[0];
    }

    /**
     * Checks the domain the collectors will read once the request is saved: a "{locale}" template
     * and its locale are harmless apart and can name the domain of another team together.
     */
    public function checkResolvedDomain(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || $this->user->isSuperAdmin()) {
            return;
        }

        $current = $this->site ?? new Site;
        $domain = (clone $current)
            ->fill(Arr::only($validator->getData(), ['primary_domain', 'domains', 'primary_locale']))
            ->resolvedPrimaryDomain();

        if ($domain !== $current->resolvedPrimaryDomain() && $this->hostIsTaken('primary_domain', $domain)) {
            $validator->errors()->add('primary_locale', self::message('primary locale'));
        }
    }

    private static function message(string $attribute): string
    {
        return "This {$attribute} is not available. Ask an administrator to add it.";
    }

    private function hostIsTaken(string $field, string $value): bool
    {
        $hosts = $this->hosts($field, $value);

        return $this->otherSites()->contains(function (Site $site) use ($hosts): bool {
            $tracked = [
                ...$this->hosts('primary_domain', (string) $site->primary_domain),
                ...$this->hosts('primary_domain', $site->resolvedPrimaryDomain()),
                ...$this->hosts('gsc_property', (string) $site->gsc_property),
                ...$this->hosts('bing_url', (string) $site->bing_url),
                ...array_merge(...array_map(fn (mixed $domain): array => $this->hosts('domains', (string) $domain), array_values($site->domains ?? []))),
            ];

            foreach ($tracked as $other) {
                // A dotless name ("com") would claim every domain under it.
                if (! str_contains($other, '.')) {
                    continue;
                }

                foreach ($hosts as $host) {
                    if (str_ends_with(".{$host}", ".{$other}") || str_ends_with(".{$other}", ".{$host}")) {
                        return true;
                    }
                }
            }

            return false;
        });
    }

    /**
     * The hosts a value can lead to. The collectors put "https://" before a domain, whatever it
     * holds: "example.com?a://b" is then example.com, although it is no URL by itself.
     *
     * @return list<string>
     */
    private function hosts(string $field, string $value): array
    {
        if ($field === 'bing_url') {
            // May be a dashboard link: compare the property the collector will read.
            $value = (string) app(KpiCollector::class)->bingApiSiteUrl($value);
        }

        $value = preg_replace('/^sc-domain:/i', '', trim($value));
        $value = str_replace('{locale}.', '', $value);

        $hosts = [];
        foreach (["https://{$value}", $value] as $url) {
            $host = parse_url($url, PHP_URL_HOST);
            $host = is_string($host) ? rtrim(mb_strtolower($host), '.') : '';

            if ($host !== '') {
                $hosts[] = preg_replace('/^www\./', '', idn_to_ascii($host) ?: $host);
            }
        }

        return $hosts;
    }

    /** @return Collection<int, Site> */
    private function otherSites(): Collection
    {
        return $this->otherSites ??= Site::withoutGlobalScopes()
            ->where('team_id', '!=', $this->user->team_id)
            ->get(['id', 'primary_domain', 'domains', 'primary_locale', 'gsc_property', 'bing_url', 'ga4_property']);
    }
}
