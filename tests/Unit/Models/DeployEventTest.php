<?php

namespace Tests\Unit\Models;

use App\Models\DeployEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeployEventTest extends TestCase
{
    use RefreshDatabase;

    private function event(array $results): DeployEvent
    {
        return DeployEvent::create([
            'application_id' => 'app-1',
            'application_name' => 'Example',
            'deployed_at' => now(),
            'smoke_test_results' => $results,
        ]);
    }

    public function test_smoke_test_results_are_redacted_on_create_and_update(): void
    {
        $event = $this->event([['url' => 'https://example.com', 'passed' => false, 'error' => 'Bearer fake-token-123456']]);

        $this->assertSame('Bearer ***', $event->fresh()->smoke_test_results[0]['error']);

        $event->update(['smoke_test_results' => [['url' => 'https://example.com', 'passed' => false, 'error' => 'ghp_FAKEfakeFAKEfake1234567890']]]);

        $this->assertSame('***', $event->fresh()->smoke_test_results[0]['error']);
    }

    public function test_results_without_secret_and_null_round_trip_unchanged(): void
    {
        $results = [['url' => 'https://example.com', 'passed' => true, 'status_code' => 200, 'response_time_ms' => 12, 'error' => null]];

        $this->assertSame($results, $this->event($results)->fresh()->smoke_test_results);

        $withoutResults = DeployEvent::create([
            'application_id' => 'app-2',
            'application_name' => 'Example',
            'deployed_at' => now(),
        ]);
        $this->assertNull($withoutResults->fresh()->smoke_test_results);
    }
}
