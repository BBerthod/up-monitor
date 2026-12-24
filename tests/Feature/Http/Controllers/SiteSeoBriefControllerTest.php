<?php

namespace Tests\Feature\Http\Controllers;

use App\Http\Requests\UpdateSiteSeoBriefRequest;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class SiteSeoBriefControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    /** @return array{User, Site} */
    private function context(): array
    {
        $team = Team::factory()->create();

        return [User::factory()->create(['team_id' => $team->id]), Site::factory()->for($team)->create()];
    }

    public function test_other_team_and_update_policy_are_enforced(): void
    {
        [$user, $site] = $this->context();
        [, $other] = $this->context();
        $this->actingAs($user)->put(route('sites.seo-brief.update', $other), ['audience' => 'No'])->assertNotFound();
        Gate::before(fn (User $user, string $ability): ?bool => $ability === 'update' ? false : null);
        $this->put(route('sites.seo-brief.update', $site), ['audience' => 'No'])->assertForbidden();
    }

    public function test_validation_uses_readable_nested_field_names(): void
    {
        [$user, $site] = $this->context();
        $this->actingAs($user)->put(route('sites.seo-brief.update', $site), [
            'money_pages' => [['url' => 'invalid']],
            'focus_topics' => [''],
            'known_competitors' => [['domain' => '']],
        ])->assertSessionHasErrors([
            'money_pages.0.url' => 'The money page URL field must be a valid URL.',
            'focus_topics.0' => 'The focus topic field is required.',
            'known_competitors.0.domain' => 'The competitor domain field is required.',
        ]);
    }

    public function test_brief_uses_shared_validation_and_records_editor(): void
    {
        [$user, $site] = $this->context();
        $payload = ['audience' => 'Lecteurs', 'money_pages' => [['url' => 'https://example.com', 'note' => 'Priorité']], 'focus_topics' => ['SEO'], 'known_competitors' => [['domain' => 'example.org', 'note' => null]], 'notes_markdown' => '<script>alert(1)</script>'];
        $this->actingAs($user)->put(route('sites.seo-brief.update', $site), $payload)->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('site_seo_briefs', ['site_id' => $site->id, 'updated_by' => $user->id, 'notes_markdown' => $payload['notes_markdown']]);
        foreach ([['audience' => str_repeat('x', 5001)], ['money_pages' => [['url' => 'invalid']]], ['known_competitors' => [['domain' => 'invalid']]], ['focus_topics' => ['']], ['notes_markdown' => str_repeat('x', 50001)]] as $invalid) {
            $validator = Validator::make($invalid, UpdateSiteSeoBriefRequest::briefRules());
            $this->assertTrue($validator->fails());
            $this->put(route('sites.seo-brief.update', $site), $invalid)->assertSessionHasErrors($validator->errors()->keys());
        }
    }

    public function test_web_form_accepts_business_name_and_brand_terms(): void
    {
        [$user, $site] = $this->context();
        $this->actingAs($user)->put(route('sites.seo-brief.update', $site), ['business_name' => 'Woodbuilder', 'brand_terms' => ['Woodbuilder Lyon']])
            ->assertRedirect()->assertSessionHas('success');
        $brief = $site->seoBrief()->sole();
        $this->assertSame('Woodbuilder', $brief->business_name);
        $this->assertSame(['Woodbuilder Lyon'], $brief->brand_terms);
        $this->put(route('sites.seo-brief.update', $site), ['brand_terms' => [str_repeat('x', 101)]])
            ->assertSessionHasErrors(['brand_terms.0' => 'The brand term field must not be greater than 100 characters.']);
    }

    public function test_web_form_accepts_the_keyword_seeding_opt_out(): void
    {
        [$user, $site] = $this->context();
        $this->actingAs($user)->put(route('sites.seo-brief.update', $site), ['keyword_seeding' => false])->assertRedirect()->assertSessionHas('success');
        $this->assertFalse($site->seoBrief()->sole()->keyword_seeding);
        $this->put(route('sites.seo-brief.update', $site), ['keyword_seeding' => 'maybe'])->assertSessionHasErrors('keyword_seeding');
    }
}
