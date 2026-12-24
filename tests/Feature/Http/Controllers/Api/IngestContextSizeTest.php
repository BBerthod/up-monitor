<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\IngestEvent;
use App\Models\IngestIssue;
use App\Models\IngestSource;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class IngestContextSizeTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, mixed>  $context */
    private function ingest(array $context): TestResponse
    {
        $source = IngestSource::query()->first() ?? IngestSource::factory()->create(['team_id' => Team::factory()->create()->id]);

        return $this->postJson('/api/ingest', [
            'type' => 'log',
            'level' => 'error',
            'message' => 'Import failed',
            'context' => $context,
        ], ['Authorization' => 'Bearer '.$source->token]);
    }

    public function test_an_oversized_context_is_replaced_by_a_marker_and_the_event_kept(): void
    {
        $this->ingest(['exception' => ['class' => 'ImportException'], 'dump' => str_repeat('x', 100_000)])->assertCreated();

        $event = IngestEvent::sole();
        $this->assertSame('Import failed', $event->message);
        $this->assertSame(['_context_dropped'], array_keys($event->context));
        $this->assertStringContainsString('65536', $event->context['_context_dropped']);
        $this->assertLessThan(500, strlen((string) $event->getRawOriginal('context')));
    }

    public function test_the_size_is_the_encoded_one(): void
    {
        // 20,000 characters, but six bytes each once encoded.
        $this->ingest(['dump' => str_repeat('é', 20_000)])->assertCreated();

        $this->assertArrayHasKey('_context_dropped', IngestEvent::sole()->context);
    }

    public function test_a_context_under_the_limit_is_stored_as_sent(): void
    {
        $context = ['dump' => str_repeat('x', 60_000)];
        $this->ingest($context)->assertCreated();

        $this->assertSame($context, IngestEvent::sole()->context);
    }

    public function test_an_oversized_event_stays_in_the_issue_of_its_exception(): void
    {
        $exception = ['exception' => ['class' => 'ImportException']];
        $this->ingest($exception)->assertCreated();
        $this->ingest($exception + ['dump' => str_repeat('x', 100_000)])->assertCreated();

        $this->assertSame(1, IngestIssue::count());
    }
}
