<?php

namespace Tests\Feature\Console;

use App\Enums\KpiSource;
use App\Mail\SiteReportMail;
use App\Models\KpiSnapshot;
use App\Models\Site;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * An alias is unique within a team and a primary domain is free text: two teams
 * can declare the same of both. The site commands run without a user, and used
 * to take whichever site matched first — another team's site, silently. A name
 * that matches several sites is now refused, and the site id picks one.
 */
class SiteCommandsTeamIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Site $siteA;

    private Site $siteB;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['siteA', 'siteB'] as $property) {
            $this->{$property} = Site::factory()->for(Team::factory())->create([
                'alias' => 'toolsexample',
                'primary_domain' => 'example.com',
                'domains' => ['example.com'],
                'amazon_tag' => 'toolsexample-20',
            ]);
        }
    }

    /** @return array<string, string> */
    private function amazonReport(): array
    {
        return [
            '--tracking-id' => 'toolsexample-20',
            '--clicks' => '200',
            '--orders' => '10',
            '--earnings' => '12.5',
        ];
    }

    public function test_kpi_record_refuses_a_name_shared_by_two_teams(): void
    {
        foreach (['toolsexample', 'example.com'] as $name) {
            $this->artisan('affiliate:kpi-record', ['site' => $name, ...$this->amazonReport()])
                ->expectsOutputToContain('ambiguous')
                ->assertFailed();
        }

        $this->assertDatabaseCount('kpi_snapshots', 0);
    }

    public function test_kpi_record_writes_on_the_site_named_by_its_id(): void
    {
        $this->artisan('affiliate:kpi-record', ['site' => (string) $this->siteB->id, ...$this->amazonReport()])
            ->assertSuccessful();

        $this->assertSame(0, KpiSnapshot::where('site_id', $this->siteA->id)->count());
        $this->assertSame(4, KpiSnapshot::where('site_id', $this->siteB->id)->count());
    }

    public function test_decision_check_refuses_a_name_shared_by_two_teams(): void
    {
        $this->artisan('affiliate:decision-check', ['site' => 'toolsexample'])
            ->expectsOutputToContain('ambiguous')
            ->assertFailed();
    }

    public function test_decision_check_reads_the_site_named_by_its_id(): void
    {
        foreach ([
            [KpiSource::GSC, 'impressions_28d', null],
            [KpiSource::GSC, 'clicks_28d', null],
            [KpiSource::GA4, 'users_28d', null],
            [KpiSource::AMAZON, 'clicks_30d', ['tracking_id' => 'toolsexample-20']],
            [KpiSource::AMAZON, 'earnings_30d', ['tracking_id' => 'toolsexample-20']],
        ] as [$source, $metric, $meta]) {
            KpiSnapshot::create([
                'site' => 'example.com',
                'site_id' => $this->siteB->id,
                'source' => $source->value,
                'metric' => $metric,
                'value' => 10,
                'period_days' => 28,
                'captured_at' => now()->subHour(),
                'meta' => $meta,
            ]);
        }

        $this->artisan('affiliate:decision-check', ['site' => (string) $this->siteB->id])
            ->expectsOutputToContain('READY:')
            ->assertSuccessful();

        $this->artisan('affiliate:decision-check', ['site' => (string) $this->siteA->id])
            ->expectsOutputToContain('NOT READY:')
            ->assertFailed();
    }

    public function test_site_report_refuses_an_alias_shared_by_two_teams(): void
    {
        Mail::fake();

        $this->artisan('sites:report', ['site' => 'toolsexample', '--to' => ['ops@example.com']])
            ->expectsOutputToContain('ambiguous')
            ->assertFailed();

        Mail::assertNothingSent();
    }

    public function test_site_report_still_accepts_an_alias_unique_across_teams(): void
    {
        Mail::fake();
        $this->siteA->update(['alias' => 'otherexample']);

        $this->artisan('sites:report', ['site' => 'otherexample', '--to' => ['ops@example.com']])
            ->assertSuccessful();

        Mail::assertSent(SiteReportMail::class, 1);
    }
}
