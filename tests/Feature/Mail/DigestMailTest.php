<?php

namespace Tests\Feature\Mail;

use App\Mail\DigestMail;
use Carbon\Carbon;
use Tests\TestCase;

class DigestMailTest extends TestCase
{
    public function test_non_human_mention_is_emphasised_in_the_changes_table(): void
    {
        $digest = [
            'period_start' => Carbon::parse('2026-09-14'),
            'period_end' => Carbon::parse('2026-09-21'),
            'narrative' => 'Quiet week.',
            'health' => [['name' => 'example.com', 'score' => 80, 'grade' => 'B', 'trend' => 'up']],
            'what_changed' => [[
                'site' => 'example.com',
                'label' => 'GA4 sessions',
                'delta_pct' => 42.5,
                'direction' => 'improvement',
                'likely_non_human' => true,
                'engagement_rate' => 3.2,
            ]],
            'action_plan' => ['actions' => []],
            'top_opportunities' => [],
            'alerts' => ['core_update_suspected' => false, 'ga4_broken_sites' => []],
            'server_health' => [],
            'report' => [
                'overall_uptime' => 99.9,
                'incident_count' => 0,
                'total_downtime_minutes' => 0,
                'best_monitor' => null,
                'worst_monitor' => null,
            ],
        ];

        $html = (new DigestMail($digest, 'Example Team'))->render();

        $this->assertMatchesRegularExpression(
            '#<strong[^>]*>likely non-human traffic \(engagement 3\.2%\)</strong>#',
            $html
        );
    }
}
