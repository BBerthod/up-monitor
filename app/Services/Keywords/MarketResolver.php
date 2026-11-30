<?php

namespace App\Services\Keywords;

use App\Models\Site;

class MarketResolver
{
    public function forPage(Site $site, string $pageUrl): ?string
    {
        $segment = explode('/', ltrim((string) parse_url($pageUrl, PHP_URL_PATH), '/'))[0];
        $markets = config('monitoring.keyword_serp.markets', []);

        foreach ($markets as $code => $attributes) {
            $prefixes = array_filter([$attributes['path_prefix'], ...($attributes['path_aliases'] ?? [])], fn (string $prefix): bool => $prefix !== '');

            if ($segment !== '' && in_array($segment, $prefixes, true)) {
                return $code;
            }
        }

        $locale = str_replace('_', '-', (string) $site->primary_locale);
        $code = array_key_exists($locale, $markets) ? $locale : strtolower(explode('-', $locale)[0]);

        return array_key_exists($code, $markets) ? $code : null;
    }

    /** @return array{location_code: int, language_code: string, gsc_country: string} */
    public function attributes(string $market): array
    {
        $attributes = config('monitoring.keyword_serp.markets')[$market];

        return [
            'location_code' => $attributes['location_code'],
            'language_code' => $attributes['language_code'],
            'gsc_country' => $attributes['gsc_country'],
        ];
    }
}
