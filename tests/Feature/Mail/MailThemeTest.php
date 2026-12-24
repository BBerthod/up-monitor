<?php

namespace Tests\Feature\Mail;

use App\Mail\DigestMail;
use App\Mail\MonitorAlertMail;
use Carbon\Carbon;
use Illuminate\Mail\Markdown;
use Tests\TestCase;

class MailThemeTest extends TestCase
{
    public function test_markdown_mails_use_the_design_system_theme(): void
    {
        $html = (string) app(Markdown::class)->render('mail.monitor-alert', [
            'event' => 'down',
            'payload' => [
                'monitor' => ['id' => 1, 'name' => 'Homepage', 'url' => 'https://alpha.example.com'],
                'incident' => ['cause' => 'timeout', 'started_at' => '2026-11-03 10:42'],
                'check' => ['status_code' => 503, 'response_time_ms' => 1200],
            ],
        ]);

        $this->assertStringContainsString('IBM Plex Sans', $html);
        $this->assertStringContainsString('#cf9c00', $html);
        $this->assertStringContainsString('border-radius: 8px', $html);
        $this->assertStringNotContainsString('laravel.com/img', $html);
    }

    public function test_monitor_alert_button_links_to_the_monitor_page_in_up(): void
    {
        $html = (new MonitorAlertMail('up', [
            'monitor' => ['id' => 42, 'name' => 'Homepage', 'url' => 'https://alpha.example.com'],
            'incident' => ['cause' => 'timeout', 'started_at' => '2026-11-03 10:42'],
            'check' => null,
        ]))->render();

        $this->assertMatchesRegularExpression(
            '/<a href="'.preg_quote(route('monitors.show', 42), '/').'"[^>]*class="button/',
            $html,
        );
        $this->assertDoesNotMatchRegularExpression('/<a href="https:\/\/alpha\.example\.com"/', $html);
    }

    public function test_table_header_cells_have_a_separator_below(): void
    {
        $html = (new DigestMail([
            'period_start' => Carbon::parse('2026-09-14'),
            'period_end' => Carbon::parse('2026-09-21'),
            'narrative' => 'Quiet week.',
            'health' => [['name' => 'example.com', 'score' => 80, 'grade' => 'B', 'trend' => 'up']],
            'what_changed' => [],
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
        ], 'Example Team'))->render();

        $this->assertMatchesRegularExpression('/<th[^>]*border-bottom:\s*1px solid #cfd5cd/', $html);
    }
}
