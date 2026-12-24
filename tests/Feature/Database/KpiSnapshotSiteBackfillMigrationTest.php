<?php

namespace Tests\Feature\Database;

use App\Models\Site;
use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class KpiSnapshotSiteBackfillMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'database/migrations/2026_11_10_230100_backfill_site_id_on_kpi_snapshots.php';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function migration(): object
    {
        return require base_path(self::PATH);
    }

    private function insertSnapshot(string $site, ?int $siteId = null, ?int $id = null, ?\DateTimeInterface $capturedAt = null): int
    {
        $row = [
            'site' => $site,
            'site_id' => $siteId,
            'source' => 'gsc',
            'metric' => 'clicks_28d',
            'value' => 1,
            'period_days' => 28,
            'captured_at' => $capturedAt ?? now(),
        ];

        if ($id !== null) {
            DB::table('kpi_snapshots')->insert($row + ['id' => $id]);

            return $id;
        }

        return DB::table('kpi_snapshots')->insertGetId($row);
    }

    private function siteIdOf(int $id): ?int
    {
        $siteId = DB::table('kpi_snapshots')->where('id', $id)->value('site_id');

        return $siteId === null ? null : (int) $siteId;
    }

    public function test_a_key_declared_by_one_site_is_attached_and_a_shared_key_stays_null(): void
    {
        $owner = Site::factory()->for(Team::factory())->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
        Site::factory()->for(Team::factory())->create(['primary_domain' => 'shared.example.com', 'domains' => ['shared.example.com']]);
        Site::factory()->for(Team::factory())->create(['primary_domain' => 'shared.example.com', 'domains' => ['shared.example.com']]);

        $unique = $this->insertSnapshot('example.com');
        $shared = $this->insertSnapshot('shared.example.com');
        $orphan = $this->insertSnapshot('orphan.example.com');

        Log::spy();
        $this->migration()->up();

        $this->assertSame($owner->id, $this->siteIdOf($unique));
        $this->assertNull($this->siteIdOf($shared));
        $this->assertNull($this->siteIdOf($orphan));
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['left_null_ambiguous'] === 1
            && $context['left_null_total'] === 2
            && $context['ambiguous_keys'] === ['shared.example.com']
            && $context['attributed_by_team'] === [
                $owner->team_id => ['keys' => 1, 'rows' => 1, 'named_keys' => ['example.com' => 1]],
            ]);
    }

    public function test_with_several_teams_a_row_older_than_its_site_stays_null(): void
    {
        Carbon::setTestNow('2026-09-01 12:00:00');
        Site::factory()->for(Team::factory())->create(['primary_domain' => 'example.org', 'domains' => ['example.org']]);
        $siteB = Site::factory()->for(Team::factory())->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);

        $before = $this->insertSnapshot('example.com', capturedAt: now()->subDays(30));
        $after = $this->insertSnapshot('example.com', capturedAt: now()->addDay());

        Log::spy();
        $this->migration()->up();

        $this->assertNull($this->siteIdOf($before));
        $this->assertSame($siteB->id, $this->siteIdOf($after));
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['several_teams'] === true
            && $context['left_null_older_than_site'] === 1
            && $context['left_null_ambiguous'] === 0
            && $context['attributed_by_team'] === [
                $siteB->team_id => ['keys' => 1, 'rows' => 1, 'named_keys' => ['example.com' => 1]],
            ]);
    }

    public function test_with_a_single_team_a_row_older_than_its_site_is_attached(): void
    {
        Carbon::setTestNow('2026-09-01 12:00:00');
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
        Site::factory()->for($team)->create(['primary_domain' => 'example.org', 'domains' => ['example.org']]);

        $before = $this->insertSnapshot('example.com', capturedAt: now()->subDays(30));

        Log::spy();
        $this->migration()->up();

        $this->assertSame($site->id, $this->siteIdOf($before));
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $context['several_teams'] === false
            && $context['left_null_older_than_site'] === 0);
    }

    public function test_reader_key_shapes_all_resolve_to_their_site(): void
    {
        $www = Site::factory()->create(['primary_domain' => 'www.example.net', 'domains' => ['www.example.net']]);
        $locales = Site::factory()->create([
            'primary_domain' => 'fr.example.org',
            'domains' => ['{locale}.example.org'],
            'locales' => ['fr', 'de'],
            'primary_locale' => 'fr',
        ]);
        $listed = Site::factory()->create(['primary_domain' => 'example.info', 'domains' => ['example.info', 'www.example.biz']]);

        $raw = $this->insertSnapshot('www.example.net');
        $stripped = $this->insertSnapshot('example.net');
        $primaryLocale = $this->insertSnapshot('fr.example.org');
        $otherLocale = $this->insertSnapshot('de.example.org');
        $alias = $this->insertSnapshot('example.biz');

        $this->migration()->up();

        $this->assertSame($www->id, $this->siteIdOf($raw));
        $this->assertSame($www->id, $this->siteIdOf($stripped));
        $this->assertSame($locales->id, $this->siteIdOf($primaryLocale));
        $this->assertSame($locales->id, $this->siteIdOf($otherLocale));
        $this->assertSame($listed->id, $this->siteIdOf($alias));
    }

    public function test_two_sites_of_one_team_sharing_a_key_leave_it_null(): void
    {
        $team = Team::factory()->create();
        Site::factory()->for($team)->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
        Site::factory()->for($team)->create(['primary_domain' => 'shop.example.com', 'domains' => ['shop.example.com', 'example.com']]);

        $row = $this->insertSnapshot('example.com');

        $this->migration()->up();

        $this->assertNull($this->siteIdOf($row));
    }

    public function test_batches_span_the_whole_id_range_and_a_rerun_moves_nothing(): void
    {
        $owner = Site::factory()->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
        $other = Site::factory()->create(['primary_domain' => 'example.org', 'domains' => ['example.org']]);

        $first = $this->insertSnapshot('example.com');
        $far = $this->insertSnapshot('example.com', id: $first + 25_000);
        $alreadySet = $this->insertSnapshot('example.com', siteId: $other->id);

        $migration = $this->migration();
        $migration->up();
        $migration->up();

        $this->assertSame($owner->id, $this->siteIdOf($first));
        $this->assertSame($owner->id, $this->siteIdOf($far));
        $this->assertSame($other->id, $this->siteIdOf($alreadySet));
    }

    public function test_down_keeps_the_attributed_rows(): void
    {
        $owner = Site::factory()->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
        $row = $this->insertSnapshot('example.com');

        $migration = $this->migration();
        $migration->up();
        $migration->down();

        $this->assertSame($owner->id, $this->siteIdOf($row));
    }
}
