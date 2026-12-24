<?php

namespace Tests\Feature\Services;

use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\Keywords\MarketResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_path_prefix_takes_precedence_over_root_locale(): void
    {
        $site = Site::factory()->create(['primary_locale' => 'en-US']);
        $resolver = app(MarketResolver::class);

        $this->assertSame('fr', $resolver->forPage($site, 'https://example.com/fr/article'));
        $this->assertSame('en-CA', $resolver->forPage($site, 'https://example.com/ca/article'));
        $this->assertSame(['location_code' => 2250, 'language_code' => 'fr', 'gsc_country' => 'fra'], $resolver->attributes('fr'));
    }

    public function test_en_pages_resolve_the_en_market_and_nl_exists(): void
    {
        $resolver = app(MarketResolver::class);
        $site = Site::factory()->create(['primary_locale' => 'fr-FR']);

        $this->assertSame('en', $resolver->forPage($site, 'https://example.com/en/article'));
        $this->assertSame('en-GB', $resolver->forPage($site, 'https://example.com/uk/article'));
        $this->assertSame('en-CA', $resolver->forPage($site, 'https://example.com/ca/article'));
        $this->assertSame('nl', $resolver->forPage($site, 'https://example.com/nl/artikel'));
        $this->assertSame('fr', $resolver->forPage($site, 'https://example.com/english/article'));
        $this->assertSame('fr', $resolver->forPage($site, 'https://example.com/'));
        $this->assertSame(['location_code' => 2528, 'language_code' => 'nl', 'gsc_country' => 'nld'], $resolver->attributes('nl'));
    }

    public function test_an_empty_path_prefix_never_matches_a_segment(): void
    {
        config(['monitoring.keyword_serp.markets' => ['xx' => ['location_code' => 1, 'language_code' => 'xx', 'gsc_country' => 'xxx', 'path_prefix' => '']]]);
        $site = Site::factory()->create(['primary_locale' => 'yy-YY']);

        $this->assertNull(app(MarketResolver::class)->forPage($site, 'https://example.com/'));
        $this->assertNull(app(MarketResolver::class)->forPage($site, 'https://example.com//x'));
    }

    public function test_root_uses_a_known_locale_and_unknown_codes_return_null(): void
    {
        foreach (['fr-FR' => 'fr', 'en-US' => 'en', 'en-CA' => 'en-CA', 'xx-XX' => null] as $locale => $expected) {
            $site = Site::factory()->create(['primary_locale' => $locale]);
            $this->assertSame($expected, app(MarketResolver::class)->forPage($site, 'https://example.com/article'));
        }
    }

    public function test_normalization_handles_unicode_and_whitespace(): void
    {
        $this->assertSame('été café', TrackedKeyword::normalize("  ÉTÉ \t CAFÉ  "));
    }
}
