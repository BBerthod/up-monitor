<?php

namespace Tests\Feature\Security;

use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Search Console, Bing and GA4 are read with one instance-wide account: naming
 * the property of another team is enough to receive its data. A property or
 * domain tracked by another team is therefore refused, whatever its spelling.
 */
class SitePropertyTeamIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $otherTeam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(PreventRequestForgery::class);

        $this->user = User::factory()->create(['team_id' => Team::factory()->create()->id]);
        $this->otherTeam = Team::factory()->create(['name' => 'Confidential Team']);
    }

    /** @param  array<string, mixed>  $attributes */
    private function trackedByOtherTeam(array $attributes = []): Site
    {
        return Site::factory()->for($this->otherTeam)->create(array_merge([
            'primary_domain' => 'victim.example.com',
            'domains' => ['victim.example.com'],
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'alias' => 'mine',
            'primary_domain' => 'mine.example.net',
            'domains' => ['mine.example.net'],
            'type' => 'wordpress',
        ], $overrides);
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function foreignValues(): array
    {
        return [
            'domain property' => ['gsc_property', 'sc-domain:victim.example.com', 'gsc_property'],
            'domain property, other case' => ['gsc_property', 'SC-Domain:Victim.Example.COM', 'gsc_property'],
            'parent domain property' => ['gsc_property', 'sc-domain:example.com', 'gsc_property'],
            'URL-prefix property' => ['gsc_property', 'http://www.victim.example.com/', 'gsc_property'],
            'subdomain property' => ['gsc_property', 'https://blog.victim.example.com/', 'gsc_property'],
            'Bing URL' => ['bing_url', 'https://victim.example.com/', 'bing_url'],
            'Bing dashboard link' => ['bing_url', 'https://www.bing.com/webmasters/?siteUrl=https://victim.example.com/', 'bing_url'],
            'primary domain' => ['primary_domain', 'www.victim.example.com', 'primary_domain'],
            'primary domain, trailing dot' => ['primary_domain', 'victim.example.com.', 'primary_domain'],
            'primary domain with a scheme and a port' => ['primary_domain', 'https://victim.example.com:443', 'primary_domain'],
            'primary domain with a path' => ['primary_domain', 'victim.example.com/shop/', 'primary_domain'],
            'primary domain hidden from the URL parser' => ['primary_domain', 'victim.example.com?a://b', 'primary_domain'],
            'locale template' => ['domains', ['{locale}.victim.example.com'], 'domains.0'],
            'GA4 id' => ['ga4_property', '123456789', 'ga4_property'],
            'GA4 resource name' => ['ga4_property', 'properties/123456789', 'ga4_property'],
            'GA4 imported form' => ['ga4_property', 'p123456789', 'ga4_property'],
            'GA4 id with a suffix' => ['ga4_property', '123456789:runReport?x=', 'ga4_property'],
        ];
    }

    #[DataProvider('foreignValues')]
    public function test_api_store_refuses_a_value_tracked_by_another_team(string $field, mixed $value, string $errorKey): void
    {
        $this->trackedByOtherTeam(['ga4_property' => 'properties/123456789']);
        Sanctum::actingAs($this->user, ['*']);

        $response = $this->postJson('/api/sites', $this->payload([$field => $value]));

        $response->assertUnprocessable()->assertJsonValidationErrors([$errorKey]);
        $this->assertStringNotContainsString('Confidential Team', $response->getContent());
        $this->assertDatabaseCount('sites', 1);
    }

    /** @return array<string, array{string, string}> */
    public static function localeTemplates(): array
    {
        return [
            'the locale is the top-level domain' => ['victim.example.{locale}', 'com'],
            'the locale completes a label' => ['vic{locale}.example.com', 'tim'],
            'the locale ends the host' => ['victim.example.com{locale}.example.net', '/'],
        ];
    }

    #[DataProvider('localeTemplates')]
    public function test_a_locale_template_is_compared_once_resolved(string $template, string $locale): void
    {
        $this->trackedByOtherTeam();
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/sites', $this->payload(['domains' => [$template], 'primary_locale' => $locale]))
            ->assertUnprocessable();
        $this->assertDatabaseCount('sites', 1);

        // In two steps: the template alone, then the locale alone.
        $id = $this->postJson('/api/sites', $this->payload(['domains' => [$template]]))->assertCreated()->json('data.id');
        $this->putJson("/api/sites/{$id}", ['primary_locale' => $locale])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['primary_locale']);
        $this->assertNull(Site::withoutGlobalScopes()->findOrFail($id)->primary_locale);
    }

    public function test_the_resolved_domain_of_another_team_is_tracked_too(): void
    {
        $this->trackedByOtherTeam([
            'primary_domain' => 'unrelated.example.org',
            'domains' => ['{locale}-shop.example.com'],
            'primary_locale' => 'fr',
        ]);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/sites', $this->payload(['gsc_property' => 'https://fr-shop.example.com/']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['gsc_property']);
    }

    public function test_an_own_locale_template_passes_and_may_change_locale(): void
    {
        $this->trackedByOtherTeam();
        Sanctum::actingAs($this->user, ['*']);

        $id = $this->postJson('/api/sites', $this->payload(['domains' => ['{locale}.mine.example.net'], 'primary_locale' => 'fr']))
            ->assertCreated()->json('data.id');

        $this->putJson("/api/sites/{$id}", ['primary_locale' => 'en-US'])->assertOk();
    }

    public function test_a_property_is_refused_when_only_another_column_of_the_other_team_names_it(): void
    {
        $this->trackedByOtherTeam([
            'primary_domain' => 'unrelated.example.org',
            'domains' => ['unrelated.example.org'],
            'bing_url' => 'https://www.bing.com/webmasters/?siteUrl=https://shop.example.com/',
        ]);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/sites', $this->payload(['gsc_property' => 'sc-domain:shop.example.com']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['gsc_property']);
    }

    public function test_web_store_refuses_a_domain_tracked_by_another_team(): void
    {
        $this->trackedByOtherTeam();

        $this->actingAs($this->user)
            ->post(route('sites.store'), $this->payload(['primary_domain' => 'victim.example.com']))
            ->assertSessionHasErrors('primary_domain');

        $this->assertDatabaseCount('sites', 1);
    }

    public function test_web_and_api_updates_refuse_a_property_tracked_by_another_team(): void
    {
        $this->trackedByOtherTeam();
        $site = Site::factory()->for($this->user->team)->create(['primary_domain' => 'mine.example.net', 'domains' => ['mine.example.net']]);
        $change = ['gsc_property' => 'sc-domain:victim.example.com'];

        $this->actingAs($this->user)->put(route('sites.update', $site), $change)->assertSessionHasErrors('gsc_property');

        Sanctum::actingAs($this->user, ['*']);
        $this->putJson("/api/sites/{$site->id}", $change)->assertUnprocessable()->assertJsonValidationErrors(['gsc_property']);

        $this->assertNull($site->fresh()->gsc_property);
    }

    public function test_an_update_that_keeps_existing_duplicates_still_passes(): void
    {
        $shared = [
            'primary_domain' => 'victim.example.com',
            'domains' => ['victim.example.com'],
            'gsc_property' => 'sc-domain:victim.example.com',
            'bing_url' => 'https://victim.example.com/',
            'ga4_property' => '123456789',
            'primary_locale' => 'fr',
        ];
        $shared['domains'] = ['{locale}.victim.example.com'];
        $this->trackedByOtherTeam($shared);
        $site = Site::factory()->for($this->user->team)->create($shared);

        $this->actingAs($this->user)
            ->put(route('sites.update', $site), $shared + ['organization' => 'Renamed'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Renamed', $site->fresh()->organization);
    }

    public function test_a_super_admin_may_track_a_property_of_another_team(): void
    {
        $this->trackedByOtherTeam();
        Sanctum::actingAs(User::factory()->superAdmin()->create(['team_id' => $this->user->team_id]), ['*']);

        $this->postJson('/api/sites', $this->payload(['gsc_property' => 'sc-domain:victim.example.com']))->assertCreated();
    }

    public function test_unrelated_values_and_the_values_of_the_own_team_pass(): void
    {
        $this->trackedByOtherTeam([
            'bing_url' => 'https://www.bing.com/webmasters/?siteUrl=https://victim.example.com/',
            'ga4_property' => '123456789',
        ]);
        Site::factory()->for($this->user->team)->create(['primary_domain' => 'mine.example.net', 'domains' => ['mine.example.net']]);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/sites', $this->payload([
            // Ends with the same characters as the tracked host without being one of its subdomains.
            'gsc_property' => 'sc-domain:notvictim.example.com',
            'bing_url' => 'https://www.bing.com/webmasters/?siteUrl=https://mine.example.net/',
            'ga4_property' => '1234567890',
        ]))->assertCreated();
    }

    public function test_unicode_and_punycode_spellings_are_the_same_domain(): void
    {
        $this->trackedByOtherTeam(['primary_domain' => 'été.example.com', 'domains' => ['été.example.com']]);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/sites', $this->payload(['gsc_property' => 'sc-domain:xn--t-9fab.example.com']))
            ->assertUnprocessable();
    }

    public function test_a_value_without_any_host_is_not_an_error(): void
    {
        $this->trackedByOtherTeam(['primary_domain' => '.', 'domains' => ['.']]);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/sites', $this->payload(['gsc_property' => 'https://', 'bing_url' => 'not a url']))->assertCreated();
    }

    public function test_a_bare_top_level_domain_saved_by_another_team_blocks_nobody(): void
    {
        $this->trackedByOtherTeam(['primary_domain' => 'net', 'domains' => ['net']]);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/sites', $this->payload())->assertCreated();
    }
}
