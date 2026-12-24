<?php

namespace Tests\Feature\Console;

use App\Enums\MilestoneCategory;
use App\Enums\MilestoneConfidence;
use App\Enums\MilestoneMetric;
use App\Models\Site;
use App\Models\SiteMilestone;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportMilestonesCommandTest extends TestCase
{
    use RefreshDatabase;

    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file !== null && is_file($this->file)) {
            unlink($this->file);
        }

        parent::tearDown();
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function writeFile(array $rows): string
    {
        $this->file = tempnam(sys_get_temp_dir(), 'milestones');
        file_put_contents($this->file, json_encode($rows));

        return $this->file;
    }

    private function row(array $overrides = []): array
    {
        return array_merge([
            'site' => 'shop.example.com',
            'date' => '2026-10-15',
            'date_fin' => null,
            'categorie' => 'contenu',
            'titre' => 'Rewrote the category pages',
            'detail' => 'Longer text',
            'effet_attendu' => 'clics',
            'source' => 'PR #12',
            'confiance' => 'haute',
        ], $overrides);
    }

    public function test_it_imports_resolving_sites_without_www_and_is_idempotent(): void
    {
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create(['primary_domain' => 'shop.example.com', 'domains' => ['shop.example.com']]);
        $file = $this->writeFile([$this->row(['site' => 'WWW.shop.example.com'])]);

        $this->artisan('milestones:import', ['file' => $file])
            ->expectsOutputToContain('created: 1, updated: 0, ignored: 0')
            ->assertSuccessful();

        $this->artisan('milestones:import', ['file' => $file])
            ->expectsOutputToContain('created: 0, updated: 1, ignored: 0')
            ->assertSuccessful();

        $milestone = SiteMilestone::withoutGlobalScopes()->sole();
        $this->assertSame($team->id, $milestone->team_id);
        $this->assertSame($site->id, $milestone->site_id);
        $this->assertSame('import', $milestone->origin->value);
        $this->assertSame('confirmed', $milestone->status->value);
        $this->assertSame(MilestoneCategory::CONTENT, $milestone->category);
        $this->assertSame(MilestoneMetric::CLICKS, $milestone->expected_metric);
        $this->assertSame(MilestoneConfidence::HIGH, $milestone->confidence);
        $this->assertSame(sha1('shop.example.com|2026-10-15|Rewrote the category pages'), $milestone->import_key);
    }

    public function test_a_star_site_is_a_global_milestone(): void
    {
        $team = Team::factory()->create();
        $file = $this->writeFile([$this->row(['site' => '*', 'categorie' => 'google'])]);

        $this->artisan('milestones:import', ['file' => $file])->assertSuccessful();

        $milestone = SiteMilestone::withoutGlobalScopes()->sole();
        $this->assertNull($milestone->site_id);
        $this->assertSame($team->id, $milestone->team_id);
        $this->assertSame(MilestoneCategory::GOOGLE, $milestone->category);
    }

    public function test_an_unknown_domain_is_skipped_and_listed(): void
    {
        Team::factory()->create();
        $file = $this->writeFile([$this->row(['site' => 'unknown.example.com'])]);

        $this->artisan('milestones:import', ['file' => $file])
            ->expectsOutputToContain('created: 0, updated: 0, ignored: 1')
            ->expectsOutputToContain('Unresolved domains: unknown.example.com')
            ->assertSuccessful();

        $this->assertSame(0, SiteMilestone::withoutGlobalScopes()->count());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $team = Team::factory()->create();
        Site::factory()->for($team)->create(['primary_domain' => 'shop.example.com', 'domains' => ['shop.example.com']]);
        $file = $this->writeFile([$this->row(), $this->row(['site' => '*', 'titre' => 'Core update'])]);

        $this->artisan('milestones:import', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('[dry-run] created: 2, updated: 0, ignored: 0')
            ->assertSuccessful();

        $this->assertSame(0, SiteMilestone::withoutGlobalScopes()->count());
    }

    public function test_it_maps_french_labels_to_enums(): void
    {
        Team::factory()->create();
        $categories = [
            'contenu' => 'content', 'technique' => 'technical', 'maillage' => 'linking', 'structure' => 'structure',
            'performance' => 'performance', 'monétisation' => 'monetization', 'monetisation' => 'monetization',
            'migration' => 'migration', 'google' => 'google', 'constat' => 'observation', 'inconnu' => 'other',
        ];
        $metrics = [
            'clics' => 'clicks', 'impressions' => 'impressions', 'ctr' => 'ctr', 'position' => 'position',
            'indexation' => 'indexing', 'revenu' => 'revenue', 'revenus' => 'revenue', 'inconnu' => null,
        ];

        $rows = [];
        foreach (array_keys($categories) as $i => $label) {
            $rows[] = $this->row(['site' => '*', 'titre' => "category {$i}", 'categorie' => $label, 'effet_attendu' => null, 'confiance' => 'moyenne']);
        }
        foreach (array_keys($metrics) as $i => $label) {
            $rows[] = $this->row(['site' => '*', 'titre' => "metric {$i}", 'effet_attendu' => $label, 'confiance' => 'basse']);
        }

        $this->artisan('milestones:import', ['file' => $this->writeFile($rows)])->assertSuccessful();

        foreach (array_values($categories) as $i => $expected) {
            $this->assertSame($expected, SiteMilestone::withoutGlobalScopes()->where('title', "category {$i}")->value('category')->value);
        }
        foreach (array_values($metrics) as $i => $expected) {
            $this->assertSame($expected, SiteMilestone::withoutGlobalScopes()->where('title', "metric {$i}")->value('expected_metric')?->value);
        }
        $this->assertSame('medium', SiteMilestone::withoutGlobalScopes()->where('title', 'category 0')->value('confidence')->value);
        $this->assertSame('low', SiteMilestone::withoutGlobalScopes()->where('title', 'metric 0')->value('confidence')->value);
    }

    public function test_the_team_option_is_required_with_several_teams(): void
    {
        $teams = Team::factory()->count(2)->create();
        $file = $this->writeFile([$this->row(['site' => '*'])]);

        $this->artisan('milestones:import', ['file' => $file])->assertFailed();
        $this->assertSame(0, SiteMilestone::withoutGlobalScopes()->count());

        $this->artisan('milestones:import', ['file' => $file, '--team' => $teams[1]->id])->assertSuccessful();
        $this->assertSame($teams[1]->id, SiteMilestone::withoutGlobalScopes()->sole()->team_id);
    }

    public function test_invalid_rows_are_ignored(): void
    {
        Team::factory()->create();
        $file = $this->writeFile([
            $this->row(['site' => '*', 'date' => '2026-13-45']),
            $this->row(['site' => '*', 'titre' => '']),
            $this->row(['site' => '*']),
        ]);

        $this->artisan('milestones:import', ['file' => $file])
            ->expectsOutputToContain('created: 1, updated: 0, ignored: 2')
            ->assertSuccessful();
    }
}
