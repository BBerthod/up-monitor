<?php

namespace Tests\Feature\Services\Vikunja;

use App\Exceptions\VikunjaException;
use App\Services\Vikunja\VikunjaClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Without a base URL the client would build a relative URL, so it must refuse
 * to send anything, through the same exception as a missing token.
 */
class VikunjaClientBaseUrlTest extends TestCase
{
    public function test_request_fails_without_calling_http_when_base_url_is_empty(): void
    {
        Http::fake();

        config()->set('vikunja.enabled', true);
        config()->set('vikunja.token', 'tk_test');
        config()->set('vikunja.base_url', null);

        try {
            app(VikunjaClient::class)->markDone(161);
            $this->fail('Expected a VikunjaException for the missing base URL.');
        } catch (VikunjaException $e) {
            $this->assertStringContainsString('base URL', $e->getMessage());
        }

        Http::assertNothingSent();
    }
}
