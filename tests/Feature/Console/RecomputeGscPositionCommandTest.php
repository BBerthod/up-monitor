<?php

namespace Tests\Feature\Console;

use App\Models\KpiSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecomputeGscPositionCommandTest extends TestCase
{
    use RefreshDatabase;

    private function snapshot(float $value, array $meta): KpiSnapshot
    {
        return KpiSnapshot::create([
            'site' => 'example.com',
            'source' => 'gsc',
            'metric' => 'position_28d',
            'value' => $value,
            'period_days' => 28,
            'captured_at' => now(),
            'meta' => $meta,
        ]);
    }

    public function test_dry_run_changes_nothing_and_apply_restores_the_gsc_position(): void
    {
        $old = $this->snapshot(8.19, [
            'raw_row' => ['impressions' => 513, 'position' => 22.0613],
            'position_source' => 'weighted_filtered',
            'queries_considered' => 4,
            'impressions_considered' => 120,
        ]);

        $this->artisan('kpis:recompute-gsc-position')->assertSuccessful();
        $this->assertEqualsWithDelta(8.19, (float) $old->fresh()->value, 0.0001);

        $this->artisan('kpis:recompute-gsc-position', ['--apply' => true])->assertSuccessful();

        $fresh = $old->fresh();
        $this->assertEqualsWithDelta(22.06, (float) $fresh->value, 0.0001);
        $this->assertSame('gsc_aggregate', $fresh->meta['position_source']);
        $this->assertEquals(513, $fresh->meta['impressions_considered']);
        $this->assertArrayNotHasKey('queries_considered', $fresh->meta);

        // The former value survives as the cleaned position, at the same instant.
        $clean = KpiSnapshot::where('metric', 'position_clean_28d')->sole();
        $this->assertEqualsWithDelta(8.19, (float) $clean->value, 0.0001);
        $this->assertTrue($clean->captured_at->equalTo($old->captured_at));

        // A rerun neither duplicates it nor touches the restored snapshot.
        $this->artisan('kpis:recompute-gsc-position', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, KpiSnapshot::where('metric', 'position_clean_28d')->count());
    }

    public function test_snapshots_without_a_usable_raw_row_and_already_fixed_ones_are_left_alone(): void
    {
        $noRaw = $this->snapshot(30.0, []);
        $noImpressions = $this->snapshot(30.0, ['raw_row' => ['impressions' => 0, 'position' => 0]]);
        $fixed = $this->snapshot(22.06, ['raw_row' => ['impressions' => 513, 'position' => 10.0], 'position_source' => 'gsc_aggregate']);

        $this->artisan('kpis:recompute-gsc-position', ['--apply' => true])->assertSuccessful();

        $this->assertEqualsWithDelta(30.0, (float) $noRaw->fresh()->value, 0.0001);
        $this->assertEqualsWithDelta(30.0, (float) $noImpressions->fresh()->value, 0.0001);
        $this->assertEqualsWithDelta(22.06, (float) $fixed->fresh()->value, 0.0001);
    }
}
