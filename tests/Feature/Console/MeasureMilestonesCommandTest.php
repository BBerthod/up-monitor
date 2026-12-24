<?php

namespace Tests\Feature\Console;

use App\Models\SeoDaily;
use App\Models\Site;
use App\Models\SiteMilestone;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MeasureMilestonesCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function seedSite(): array
    {
        $site = Site::factory()->create();
        $milestone = SiteMilestone::factory()->forSite($site)->create(['occurred_on' => '2026-09-01']);

        $rows = [];
        foreach (['2026-08-04' => 28, '2026-09-08' => 28] as $start => $days) {
            for ($i = 0; $i < $days; $i++) {
                $rows[] = [
                    'site_id' => $site->id, 'engine' => 'google', 'day' => Carbon::parse($start)->addDays($i)->toDateString(),
                    'clicks' => $start === '2026-08-04' ? 10 : 15, 'impressions' => 100, 'ctr' => 0.1, 'position' => 10,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }
        SeoDaily::insert($rows);

        return [$site, $milestone];
    }

    public function test_it_measures_every_site_or_only_the_given_one(): void
    {
        Carbon::setTestNow('2026-11-11 10:00:00');
        [$site, $milestone] = $this->seedSite();
        [, $otherMilestone] = $this->seedSite();

        $this->artisan('milestones:measure', ['--site' => $site->id])
            ->expectsOutputToContain('Measured 1 milestone(s).')
            ->assertExitCode(0);

        $this->assertSame('clear', $milestone->fresh()->impact_verdict->value);
        $this->assertNull($otherMilestone->fresh()->impact_computed_at);

        $this->artisan('milestones:measure')
            ->expectsOutputToContain('Measured 2 milestone(s).')
            ->assertExitCode(0);

        $this->assertNotNull($otherMilestone->fresh()->impact_computed_at);
    }

    public function test_it_rejects_a_non_numeric_site(): void
    {
        $this->artisan('milestones:measure', ['--site' => 'abc'])->assertExitCode(1);
    }

    public function test_it_is_scheduled_daily_at_0430_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'milestones:measure'));

        $this->assertNotNull($event);
        $this->assertSame('30 4 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
