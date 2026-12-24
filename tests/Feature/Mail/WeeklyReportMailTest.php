<?php

namespace Tests\Feature\Mail;

use App\Enums\RecommendationKind;
use App\Enums\RecommendationLevel;
use App\Jobs\SendWeeklyReports;
use App\Mail\WeeklyReportMail;
use App\Models\Monitor;
use App\Models\Site;
use App\Models\SiteRecommendation;
use App\Models\Team;
use App\Models\User;
use App\Services\WeeklyReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class WeeklyReportMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-10 08:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function teamWithMonitor(): array
    {
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create(['alias' => 'alpha']);
        Monitor::factory()->for($team)->create(['site_id' => $site->id, 'name' => 'Homepage']);

        return [$team, $site];
    }

    public function test_block_lists_problems_and_actions_with_a_link_to_the_week_page(): void
    {
        [$team, $site] = $this->teamWithMonitor();
        SiteRecommendation::factory()->forSite($site)->impact(RecommendationLevel::HIGH)->effort(RecommendationLevel::LOW)->create(['title' => 'Thin category pages']);
        SiteRecommendation::factory()->forSite($site)->kind(RecommendationKind::ACTION)->create(['title' => 'Add internal links']);
        SiteRecommendation::factory()->forSite($site)->kind(RecommendationKind::OPPORTUNITY)->create(['title' => 'Opportunity only counted']);

        $html = (new WeeklyReportMail(app(WeeklyReportService::class)->generate($team), $team->name))->render();

        $this->assertStringContainsString('Weekly analysis', $html);
        $this->assertStringContainsString('Thin category pages', $html);
        $this->assertStringContainsString('Add internal links', $html);
        $this->assertStringContainsString('alpha', $html);
        $this->assertStringContainsString('impact: high', $html);
        $this->assertStringContainsString('effort: low', $html);
        $this->assertStringContainsString(config('app.url').'/week', $html);
        $this->assertStringNotContainsString('Opportunity only counted', $html);
    }

    public function test_block_is_capped_at_five_per_list(): void
    {
        [$team, $site] = $this->teamWithMonitor();
        foreach (range(1, 7) as $i) {
            SiteRecommendation::factory()->forSite($site)->create(['title' => "Problem number {$i}"]);
        }

        $html = (new WeeklyReportMail(app(WeeklyReportService::class)->generate($team), $team->name))->render();

        $this->assertSame(5, substr_count($html, 'Problem number'));
    }

    public function test_block_is_absent_without_a_recent_open_recommendation(): void
    {
        [$team, $site] = $this->teamWithMonitor();
        SiteRecommendation::factory()->forSite($site)->done()->create();
        SiteRecommendation::factory()->forSite($site)->seenOn('2026-10-01')->create();

        $report = app(WeeklyReportService::class)->generate($team);
        $html = (new WeeklyReportMail($report, $team->name))->render();

        $this->assertNull($report['weekly_analysis']);
        $this->assertStringNotContainsString('Weekly analysis', $html);
        $this->assertStringNotContainsString('/week', $html);
        $this->assertStringContainsString('Weekly Uptime Report', $html);
    }

    public function test_mail_without_the_block_is_the_same_as_before_the_feature(): void
    {
        [$team] = $this->teamWithMonitor();
        $report = app(WeeklyReportService::class)->generate($team);

        $legacy = $report;
        unset($legacy['weekly_analysis']);

        $this->assertSame(
            (new WeeklyReportMail($legacy, $team->name))->render(),
            (new WeeklyReportMail($report, $team->name))->render(),
        );
    }

    public function test_job_sends_the_block_only_with_the_teams_own_recommendations(): void
    {
        Mail::fake();
        [$team, $site] = $this->teamWithMonitor();
        User::factory()->create(['team_id' => $team->id, 'weekly_report_enabled' => true]);
        SiteRecommendation::factory()->forSite($site)->create(['title' => 'Mine']);
        SiteRecommendation::factory()->create(['title' => 'Foreign']);

        (new SendWeeklyReports)->handle(app(WeeklyReportService::class));

        Mail::assertSent(WeeklyReportMail::class, function (WeeklyReportMail $mail): bool {
            return array_column($mail->report['weekly_analysis']['problems'], 'title') === ['Mine'];
        });
    }
}
