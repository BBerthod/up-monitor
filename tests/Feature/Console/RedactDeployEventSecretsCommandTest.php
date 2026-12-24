<?php

namespace Tests\Feature\Console;

use App\Models\DeployEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RedactDeployEventSecretsCommandTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'ghs_FAKE_eyJhbGciOiJIUzI1NiJ9.eyJmYWtlIjoicGF5bG9hZCJ9.c2lnbmF0dXJl';

    private function event(): DeployEvent
    {
        return DeployEvent::create([
            'application_id' => 'app-1',
            'application_name' => 'Example',
            'deployed_at' => now(),
            'smoke_test_status' => 'failed',
            'smoke_test_results' => [['url' => 'https://example.com', 'passed' => false, 'error' => 'Build failed']],
        ]);
    }

    /** Inserts a row the way it looked before the fix: the secret is stored in clear. */
    private function leakyEvent(): DeployEvent
    {
        $event = $this->event();

        DB::table('deploy_events')->where('id', $event->id)->update([
            'smoke_test_results' => json_encode([[
                'url' => 'https://example.com',
                'passed' => false,
                'error' => 'git clone https\://oauth2\:'.self::SECRET.'@github.com/Owner/Repo.git',
            ]]),
        ]);

        return $event;
    }

    private function storedResults(DeployEvent $event): string
    {
        return (string) DB::table('deploy_events')->where('id', $event->id)->value('smoke_test_results');
    }

    public function test_dry_run_reports_ids_without_writing_or_printing_the_secret(): void
    {
        $leaky = $this->leakyEvent();
        $this->event();

        $this->artisan('deploy-events:redact-secrets')
            ->expectsOutputToContain('1 deploy event(s) to redact: '.$leaky->id)
            ->doesntExpectOutputToContain('ghs_FAKE')
            ->assertExitCode(0);

        $this->assertStringContainsString('ghs_FAKE', $this->storedResults($leaky));
    }

    public function test_force_redacts_stored_results_and_is_idempotent(): void
    {
        $leaky = $this->leakyEvent();

        $this->artisan('deploy-events:redact-secrets', ['--force' => true])
            ->expectsOutputToContain('1 deploy event(s) redacted: '.$leaky->id)
            ->assertExitCode(0);

        $stored = $this->storedResults($leaky);
        $this->assertStringNotContainsString('ghs_FAKE', $stored);
        $this->assertStringNotContainsString('eyJhbGci', $stored);
        $this->assertStringContainsString('***@github.com', $stored);

        $this->artisan('deploy-events:redact-secrets', ['--force' => true])
            ->expectsOutputToContain('No deploy event contains a secret.')
            ->assertExitCode(0);

        $this->assertSame($stored, $this->storedResults($leaky));
    }
}
