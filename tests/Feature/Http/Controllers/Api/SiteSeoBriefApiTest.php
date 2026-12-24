<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\Site;
use App\Models\SiteMilestone;
use App\Models\SiteSeoBrief;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SiteSeoBriefApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    private function userWithSite(): array
    {
        $site = Site::factory()->create();

        return [User::factory()->create(['team_id' => $site->team_id]), $site];
    }

    public function test_routes_require_authentication_and_their_respective_abilities(): void
    {
        [$user, $site] = $this->userWithSite();
        $url = "/api/sites/{$site->id}/seo-brief";
        $this->getJson($url)->assertUnauthorized();
        $this->putJson($url, [])->assertUnauthorized();
        Sanctum::actingAs($user, ['sites:read']);
        $this->getJson($url)->assertForbidden();
        $this->putJson($url, [])->assertForbidden();
        Sanctum::actingAs($user, ['seo:read']);
        $this->putJson($url, [])->assertForbidden();
        Sanctum::actingAs($user, ['seo:write']);
        $this->getJson($url)->assertForbidden();
    }

    public function test_other_teams_are_refused(): void
    {
        [$user] = $this->userWithSite();
        $foreign = Site::factory()->create();
        Sanctum::actingAs($user, ['seo:read', 'seo:write']);
        $this->getJson("/api/sites/{$foreign->id}/seo-brief")->assertNotFound();
        $this->putJson("/api/sites/{$foreign->id}/seo-brief", [])->assertForbidden();
    }

    public function test_missing_brief_has_null_fields_and_no_milestones(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read']);
        $this->getJson("/api/sites/{$site->id}/seo-brief")->assertOk()->assertExactJson(['data' => [
            'id' => null, 'site_id' => null, 'audience' => null, 'money_pages' => null,
            'focus_topics' => null, 'known_competitors' => null, 'notes_markdown' => null,
            'business_name' => null, 'brand_terms' => null, 'keyword_seeding' => true, 'updated_by' => null, 'created_at' => null, 'updated_at' => null, 'recent_milestones' => [],
        ]]);
    }

    public function test_read_includes_the_last_twenty_site_milestones_using_the_existing_resource(): void
    {
        [$user, $site] = $this->userWithSite();
        $brief = SiteSeoBrief::factory()->for($site)->create();
        for ($i = 0; $i < 21; $i++) {
            SiteMilestone::factory()->forSite($site)->create(['occurred_on' => now()->subDays($i)->toDateString(), 'title' => "Action {$i}"]);
        }
        SiteMilestone::factory()->create(['occurred_on' => now()->addDay()]);
        Sanctum::actingAs($user, ['seo:read']);
        $this->getJson("/api/sites/{$site->id}/seo-brief")->assertOk()
            ->assertJsonPath('data.audience', $brief->audience)
            ->assertJsonPath('data.money_pages', $brief->money_pages)
            ->assertJsonCount(20, 'data.recent_milestones')
            ->assertJsonPath('data.recent_milestones.0.title', 'Action 0')
            ->assertJsonPath('data.recent_milestones.19.title', 'Action 19')
            ->assertJsonStructure(['data' => ['recent_milestones' => [['id', 'site_id', 'is_global', 'occurred_on', 'ended_on', 'category', 'title', 'detail', 'expected_metric', 'source', 'confidence', 'origin', 'status', 'deploy_event_id', 'import_key', 'impact', 'created_at', 'updated_at']]]]);
    }

    public function test_put_upserts_preserves_omitted_fields_and_records_the_editor(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:write']);
        $url = "/api/sites/{$site->id}/seo-brief";
        $markdown = "  # Notes\n\n<script>alert('raw')</script>\n  ";
        $payload = [
            'audience' => 'Publishers', 'money_pages' => [['url' => 'https://example.com/a', 'note' => 'Revenue']],
            'focus_topics' => ['SEO'], 'known_competitors' => [['domain' => 'example.org', 'note' => 'Competitor']],
            'notes_markdown' => $markdown,
        ];
        $this->putJson($url, $payload)->assertOk()->assertJsonPath('data.notes_markdown', $markdown);
        $brief = $site->seoBrief()->sole();
        $this->assertSame($user->id, $brief->updated_by);
        $this->assertSame(now()->toDateTimeString(), $brief->fresh()->updated_at->toDateTimeString());
        $editor = User::factory()->create(['team_id' => $site->team_id]);
        Sanctum::actingAs($editor, ['seo:write']);
        $this->putJson($url, ['audience' => null])->assertOk()->assertJsonPath('data.audience', null)
            ->assertJsonPath('data.money_pages', $payload['money_pages'])->assertJsonPath('data.notes_markdown', $markdown)
            ->assertJsonPath('data.updated_by', $editor->id);
        $this->assertSame(1, SiteSeoBrief::count());
        $this->putJson($url, ['notes_markdown' => ''])->assertOk()->assertJsonPath('data.notes_markdown', '');
        $this->putJson($url, ['notes_markdown' => null])->assertOk()->assertJsonPath('data.notes_markdown', null);
    }

    public function test_put_stores_and_returns_business_name_and_brand_terms(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read', 'seo:write']);
        $url = "/api/sites/{$site->id}/seo-brief";
        $this->putJson($url, ['business_name' => 'Woodbuilder', 'brand_terms' => ['Woodbuilder Lyon', 'KW Collection']])->assertOk()
            ->assertJsonPath('data.business_name', 'Woodbuilder')
            ->assertJsonPath('data.brand_terms', ['Woodbuilder Lyon', 'KW Collection']);
        $this->assertSame(['Woodbuilder Lyon', 'KW Collection'], $site->seoBrief()->sole()->brand_terms);
        $this->getJson($url)->assertOk()->assertJsonPath('data.business_name', 'Woodbuilder')
            ->assertJsonPath('data.brand_terms.1', 'KW Collection');
        $this->putJson($url, ['brand_terms' => null])->assertOk()
            ->assertJsonPath('data.brand_terms', null)->assertJsonPath('data.business_name', 'Woodbuilder');
    }

    public function test_put_stores_and_returns_the_keyword_seeding_opt_out(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read', 'seo:write']);
        $url = "/api/sites/{$site->id}/seo-brief";
        $this->putJson($url, ['keyword_seeding' => false])->assertOk()->assertJsonPath('data.keyword_seeding', false);
        $this->assertFalse($site->seoBrief()->sole()->keyword_seeding);
        $this->putJson($url, ['audience' => 'Owners'])->assertOk()->assertJsonPath('data.keyword_seeding', false);
        $this->getJson($url)->assertOk()->assertJsonPath('data.keyword_seeding', false);
        $this->putJson($url, ['keyword_seeding' => true])->assertOk()->assertJsonPath('data.keyword_seeding', true);
    }

    public static function invalidBriefs(): array
    {
        return [
            'business name length' => [['business_name' => str_repeat('a', 201)], 'business_name'],
            'business name type' => [['business_name' => ['Woodbuilder']], 'business_name'],
            'brand terms count' => [['brand_terms' => array_fill(0, 21, 'term')], 'brand_terms'],
            'brand term length' => [['brand_terms' => [str_repeat('a', 101)]], 'brand_terms.0'],
            'brand term type' => [['brand_terms' => [['Woodbuilder']]], 'brand_terms.0'],
            'brand terms object' => [['brand_terms' => ['main' => 'Woodbuilder']], 'brand_terms'],
            'keyword seeding' => [['keyword_seeding' => 'maybe'], 'keyword_seeding'],
            'audience' => [['audience' => str_repeat('a', 5001)], 'audience'],
            'pages count' => [['money_pages' => array_fill(0, 101, ['url' => 'https://example.com'])], 'money_pages'],
            'page URL' => [['money_pages' => [['url' => 'invalid']]], 'money_pages.0.url'],
            'page URL length' => [['money_pages' => [['url' => 'https://example.com/'.str_repeat('a', 2048)]]], 'money_pages.0.url'],
            'page note' => [['money_pages' => [['url' => 'https://example.com', 'note' => str_repeat('a', 501)]]], 'money_pages.0.note'],
            'topics count' => [['focus_topics' => array_fill(0, 51, 'topic')], 'focus_topics'],
            'topic length' => [['focus_topics' => [str_repeat('a', 121)]], 'focus_topics.0'],
            'competitors count' => [['known_competitors' => array_fill(0, 101, ['domain' => 'example.com'])], 'known_competitors'],
            'competitor domain' => [['known_competitors' => [['domain' => 'https://example.com/path']]], 'known_competitors.0.domain'],
            'competitor note' => [['known_competitors' => [['domain' => 'example.com', 'note' => str_repeat('a', 501)]]], 'known_competitors.0.note'],
            'markdown' => [['notes_markdown' => str_repeat('a', 50001)], 'notes_markdown'],
            'object instead of list' => [['focus_topics' => ['topic' => 'SEO']], 'focus_topics'],
        ];
    }

    #[DataProvider('invalidBriefs')]
    public function test_put_validates_each_limit(array $payload, string $field): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:write']);
        $this->putJson("/api/sites/{$site->id}/seo-brief", $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame(0, SiteSeoBrief::count());
    }
}
