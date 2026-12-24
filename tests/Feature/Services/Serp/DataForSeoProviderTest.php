<?php

namespace Tests\Feature\Services\Serp;

use App\Services\DataForSeo\DataForSeoClient;
use App\Services\Serp\DataForSeoProvider;
use App\Services\Serp\SerpProviderException;
use App\Services\Serp\SerpProviderRegistry;
use App\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class DataForSeoProviderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.dataforseo.login' => 'test-login', 'services.dataforseo.password' => 'test-password']);
        CircuitBreaker::reset('dataforseo');
        Http::preventStrayRequests();
    }

    public function test_posts_the_five_french_queries_without_changing_text_or_locale(): void
    {
        $requests = [];
        foreach ([144, 157, 145, 112, 162] as $id) {
            $fixture = json_decode(file_get_contents(base_path("tests/Fixtures/serp/reconstructed/{$id}.json")), true, flags: JSON_THROW_ON_ERROR);
            $requests[] = ['tracked_keyword_id' => $id, 'keyword' => $fixture['tasks'][0]['result'][0]['keyword'], 'location_code' => 2250, 'language_code' => 'fr', 'depth' => 20];
        }
        Http::fake(fn (Request $request) => Http::response(['status_code' => 20000, 'tasks' => array_map(
            fn (array $entry) => ['status_code' => 20100, 'id' => 'posted-'.$entry['tag'], 'cost' => 0.0012, 'data' => $entry], $request->data(),
        )]));
        $result = app(DataForSeoProvider::class)->post($requests);
        $this->assertCount(5, $result['accepted']);
        Http::assertSentCount(1);
        $sent = Http::recorded()[0][0]->data();
        foreach ($requests as $index => $expected) {
            $this->assertSame([
                'keyword' => $expected['keyword'], 'location_code' => 2250, 'language_code' => 'fr',
                'device' => 'desktop', 'depth' => 20, 'resolve_poisoned_results' => true, 'tag' => (string) $expected['tracked_keyword_id'],
            ], $sent[$index]);
        }
    }

    public function test_retains_restored_organic_ranks_from_checks_and_the_verification_request_echo(): void
    {
        $fixture = $this->fixture('advanced');
        $fixture['tasks'][0]['data']['resolve_poisoned_results'] = true;
        $items = &$fixture['tasks'][0]['result'][0]['items'];
        $expected = [];
        foreach ($items as &$item) {
            if ($item['type'] === 'organic') {
                $item['checks'] = ['is_image', 'from_web'];
                $expected[] = ['rank_absolute' => $item['rank_absolute'], 'rank_group' => $item['rank_group']];
                break;
            }
        }
        unset($item);
        $items[0]['checks'] = ['from_web']; // A feature block cannot be a restored organic rank.
        Http::fakeSequence()->push($fixture)->push($this->fixture('advanced'));
        $restored = app(DataForSeoProvider::class)->fetch('restored')->providerMetadata;
        $this->assertTrue($restored['request']['resolve_poisoned_results']);
        $this->assertNotEmpty($expected);
        $this->assertSame($expected, $restored['from_web']);
        $this->assertSame([], app(DataForSeoProvider::class)->fetch('unmarked')->providerMetadata['from_web']);
    }

    public function test_non_array_checks_do_not_prevent_collecting_a_provider_result(): void
    {
        $responses = Http::fakeSequence();
        foreach ([null, 'from_web', 42, false] as $checks) {
            $fixture = $this->fixture('advanced');
            foreach ($fixture['tasks'][0]['result'][0]['items'] as &$item) {
                $item['checks'] = $checks;
            }
            unset($item);
            $responses->push($fixture);
        }
        foreach (range(1, 4) as $index) {
            $serp = app(DataForSeoProvider::class)->fetch('malformed-checks-'.$index);
            $this->assertCount(6, $serp->items);
            $this->assertSame([], $serp->providerMetadata['from_web']);
        }
    }

    public function test_captures_allowlisted_request_echo_and_effective_response_without_secrets_or_inferred_defaults(): void
    {
        $fixture = $this->fixture('advanced');
        $fixture['tasks'][0]['data'] = ['keyword' => 'standing desk', 'depth' => 20, 'location_code' => 2250, 'language_code' => 'fr', 'device' => 'desktop', 'password' => 'secret', 'extra' => ['authorization' => 'secret']];
        $fixture['tasks'][0]['result'][0] += ['check_url' => 'https://www.google.com/search?q=standing+desk', 'se_domain' => 'google.com', 'location_code' => 2250, 'language_code' => 'fr', 'device' => 'desktop', 'secret' => 'secret'];
        Http::fakeSequence()->push($fixture);
        $metadata = app(DataForSeoProvider::class)->fetch('known-task')->providerMetadata;
        $this->assertSame('known-task', $metadata['provider_task_id']);
        $this->assertSame('provider_task_data', $metadata['request_source']);
        $this->assertSame(2250, $metadata['request']['location_code']);
        $this->assertSame('desktop', $metadata['request']['device']);
        $this->assertArrayNotHasKey('se_domain', $metadata['request']);
        $this->assertSame('google.com', $metadata['response']['se_domain']);
        $this->assertSame(2840, $metadata['response']['location_code']);
        $this->assertSame('https://www.google.com/search?q=standing+desk', $metadata['response']['check_url']);
        $this->assertSame(6, array_sum($metadata['items_by_type']));
        $this->assertStringNotContainsString('secret', json_encode($metadata));
    }

    public function test_missing_either_credential_disables_all_calls_without_logging_errors(): void
    {
        Http::fake();
        Log::spy();
        foreach (['login', 'password'] as $missing) {
            config(['services.dataforseo.login' => 'test-login', 'services.dataforseo.password' => 'test-password']);
            config(["services.dataforseo.{$missing}" => '']);
            $provider = app(DataForSeoProvider::class);
            $this->assertFalse($provider->isConfigured());
            $this->assertSame(['accepted' => [], 'rejected' => [], 'unconfirmed' => []], $provider->post($this->requests(1)));
            $this->assertSame([], $provider->readyTasks());
            $this->assertNull($provider->fetch('test-id'));
        }
        Http::assertNothingSent();
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_posts_150_requests_in_batches_with_basic_auth_and_standard_queue(): void
    {
        config(['services.dataforseo.base_url' => 'https://sandbox.dataforseo.com']);
        Http::fakeSequence()->push($this->fixture('posted-100'))->push($this->fixture('posted-50'));
        $result = app(DataForSeoProvider::class)->post($this->requests(150));

        Http::assertSentCount(2);
        $sent = Http::recorded();
        $this->assertCount(100, $sent[0][0]->data());
        $this->assertCount(50, $sent[1][0]->data());
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://sandbox.dataforseo.com/v3/serp/google/organic/task_post'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('test-login:test-password'))
            && $request[0]['tag'] === '1'
            && $request[0]['device'] === 'desktop'
            && $request[0]['location_code'] === 2840
            && $request[0]['language_code'] === 'en'
            && $request[0]['depth'] === 20
            && $request[0]['resolve_poisoned_results'] === true
            && ! isset($request[0]['priority']));
        $this->assertCount(150, $result['accepted']);
        $this->assertSame([], $result['rejected']);
        $this->assertSame([
            'tracked_keyword_id' => 1,
            'provider_task_id' => '11141200-1535-0066-0000-000000000001',
            'cost_usd' => 0.0012,
            'depth' => 20,
        ], $result['accepted'][0]);
        $this->assertSame(150, $result['accepted'][149]['tracked_keyword_id']);
    }

    public function test_maps_by_returned_tag_and_reports_rejected_tasks(): void
    {
        $fixture = $this->fixture('rejected');
        $fixture['tasks'] = array_reverse($fixture['tasks']);
        Http::fakeSequence()->push($fixture);
        $result = app(DataForSeoProvider::class)->post($this->requests(2));
        $this->assertCount(1, $result['accepted']);
        $this->assertSame(1, $result['accepted'][0]['tracked_keyword_id']);
        $this->assertSame([['tracked_keyword_id' => 2, 'reason' => 'Invalid Field: location_code.']], $result['rejected']);
        $this->assertSame([], $result['unconfirmed']);
    }

    public function test_later_batch_outage_preserves_earlier_acceptances(): void
    {
        Http::fakeSequence()->push($this->fixture('posted-100'))->push([], 503);
        $result = app(DataForSeoProvider::class)->post($this->requests(150));
        $this->assertCount(100, $result['accepted']);
        $this->assertCount(50, $result['unconfirmed']);
        $this->assertSame([], $result['rejected']);
        Http::assertSentCount(2);
    }

    public function test_timeout_and_missing_acknowledgement_are_unconfirmed_not_rejected(): void
    {
        Http::fakeSequence()->pushFailedConnection('Operation timed out after 30001 milliseconds');
        $result = app(DataForSeoProvider::class)->post($this->requests(2));
        $this->assertSame([], $result['accepted']);
        $this->assertSame([], $result['rejected']);
        $this->assertSame([1, 2], array_column($result['unconfirmed'], 'tracked_keyword_id'));

        $created = $this->fixture('posted');
        unset($created['tasks'][0]['cost']);
        Http::fakeSequence()->push($created);
        $result = app(DataForSeoProvider::class)->post($this->requests(2));
        $this->assertSame([], $result['accepted']);
        $this->assertSame([1, 2], array_column($result['unconfirmed'], 'tracked_keyword_id'));
    }

    public function test_error_status_answered_by_the_api_is_an_explicit_rejection(): void
    {
        Http::fakeSequence()->push(['status_code' => 40200, 'status_message' => 'Payment Required.', 'tasks' => null])
            ->push(['status_code' => 40100, 'status_message' => 'Unauthorized.'], 401)
            ->push(['status_code' => 50000, 'status_message' => 'Internal Error.', 'tasks' => null]);
        $provider = app(DataForSeoProvider::class);
        foreach (['rejected', 'rejected', 'unconfirmed'] as $expected) {
            $result = $provider->post($this->requests(1));
            $this->assertCount(1, $result[$expected]);
            $this->assertSame([], $result['accepted']);
        }
    }

    public function test_open_circuit_prevents_calls(): void
    {
        Http::fake();
        CircuitBreaker::recordFailure('dataforseo', 1);
        $result = app(DataForSeoProvider::class)->post($this->requests(1));
        $this->assertCount(1, $result['rejected']);
        $this->assertSame([], $result['unconfirmed']);
        Http::assertNothingSent();
    }

    public function test_ready_tasks_and_pending_fetch_follow_the_api_envelopes(): void
    {
        Http::fakeSequence()->push($this->fixture('ready'))->push($this->fixture('queued'));
        $provider = app(DataForSeoProvider::class);
        $ready = $provider->readyTasks();
        $this->assertCount(1, $ready);
        $this->assertSame(['11141200-1535-0066-0000-000000000001', '1'], [$ready[0]['id'], $ready[0]['tag']]);
        $this->assertSame('2026-11-14T10:00:00+00:00', $ready[0]['posted_at']->toIso8601String());
        $ids = array_column($ready, 'id');
        $this->assertNull($provider->fetch($ids[0]));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/tasks_ready'));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/task_get/advanced/'.$ids[0]));
    }

    public function test_fetch_preserves_every_item_type_and_extracts_ai_references(): void
    {
        Http::fakeSequence()->push($this->fixture('advanced'));
        $serp = app(DataForSeoProvider::class)->fetch('test-id');
        $this->assertNotNull($serp);
        $this->assertSame('2026-11-14T10:01:00+00:00', $serp->checkedAt->toIso8601String());
        $this->assertSame('standing desk', $serp->keyword);
        $this->assertCount(6, $serp->items);
        $this->assertSame(['ai_overview', 'organic', 'people_also_ask', 'organic', 'organic', 'related_searches'], array_column($serp->items, 'type'));
        $this->assertSame([
            'rank_absolute' => 5, 'rank_group' => 2, 'type' => 'organic',
            'domain' => 'shop.example.com', 'url' => 'https://shop.example.com/desks/', 'title' => 'Our shop', 'name' => null,
        ], $serp->items[4]);
        $this->assertSame('', $serp->items[0]['domain']);
        $this->assertNull($serp->items[0]['url']);
        $this->assertSame([
            ['domain' => 'blog.example.com', 'url' => 'https://blog.example.com/desks'],
            ['domain' => 'other.test', 'url' => 'https://other.test/desk'],
        ], $serp->aiOverviewReferences);
    }

    public function test_fetch_reads_sites_behind_goto_links_knowledge_panels_and_local_blocks(): void
    {
        $goto = 'https://google.com/goto?url=https%3A%2F%2Fexample.test';
        Http::fakeSequence()->push($this->advanced([
            ['type' => 'organic', 'rank_group' => 1, 'rank_absolute' => 1, 'domain' => 'google.com', 'url' => $goto,
                'breadcrumb' => 'https://fashionshop.fr', 'website_name' => 'KW Collection', 'title' => 'Bijoux'],
            ['type' => 'organic', 'rank_group' => 2, 'rank_absolute' => 2, 'domain' => 'www.google.com', 'url' => $goto,
                'breadcrumb' => 'https://tidudi.fr › bibliotheque-riddles', 'title' => 'Énigmes'],
            ['type' => 'organic', 'rank_group' => 3, 'rank_absolute' => 3, 'domain' => 'google.com', 'url' => $goto,
                'breadcrumb' => 'Plus de 200 abonnés', 'website_name' => 'Instagram · fashionshop_officiel', 'title' => 'Post'],
            ['type' => 'organic', 'rank_group' => 4, 'rank_absolute' => 4, 'domain' => 'shop.test', 'url' => $goto,
                'breadcrumb' => 'https://shop.test/path', 'title' => 'Shop'],
            ['type' => 'knowledge_graph', 'rank_group' => 1, 'rank_absolute' => 5, 'url' => 'https://fashionshop.fr/', 'title' => 'KW Collection'],
            ['type' => 'local_pack', 'rank_group' => 2, 'rank_absolute' => 6, 'domain' => 'woodbuilder.fr', 'url' => 'https://woodbuilder.fr/', 'title' => 'Woodbuilder'],
            ['type' => 'hotels_pack', 'rank_group' => 1, 'rank_absolute' => 7, 'title' => 'Adresses', 'items' => [
                ['type' => 'hotels_pack_element', 'title' => 'Le Comptoir', 'domain' => 'www.google.com', 'url' => $goto],
                ['type' => 'hotels_pack_element', 'title' => 'Woodbuilder', 'domain' => 'www.google.com', 'url' => $goto],
            ]],
            ['type' => 'ai_overview', 'rank_group' => 1, 'rank_absolute' => 8, 'items' => [['type' => 'ai_overview_element', 'references' => [
                ['domain' => 'google.com', 'url' => $goto, 'breadcrumb' => 'https://fashionshop.fr › bagues'],
                ['domain' => 'other.test', 'url' => 'https://other.test/a'],
            ]]]],
        ]));
        $serp = app(DataForSeoProvider::class)->fetch('test-id');

        $this->assertSame(['organic', 'organic', 'organic', 'organic', 'knowledge_graph', 'local_pack', 'local_pack', 'local_pack', 'ai_overview'], array_column($serp->items, 'type'));
        $this->assertSame([
            'rank_absolute' => 1, 'rank_group' => 1, 'type' => 'organic',
            'domain' => 'fashionshop.fr', 'url' => null, 'title' => 'Bijoux', 'name' => 'KW Collection',
        ], $serp->items[0]);
        $this->assertSame('tidudi.fr', $serp->items[1]['domain']);
        $this->assertSame(['google.com', null, 'Instagram · fashionshop_officiel'], [$serp->items[2]['domain'], $serp->items[2]['url'], $serp->items[2]['name']]);
        $this->assertSame(['shop.test', null], [$serp->items[3]['domain'], $serp->items[3]['url']]);
        $this->assertSame(['fashionshop.fr', 'https://fashionshop.fr/', null], [$serp->items[4]['domain'], $serp->items[4]['url'], $serp->items[4]['name']]);
        $this->assertSame([
            'rank_absolute' => 6, 'rank_group' => 2, 'type' => 'local_pack',
            'domain' => 'woodbuilder.fr', 'url' => 'https://woodbuilder.fr/', 'title' => 'Woodbuilder', 'name' => 'Woodbuilder',
        ], $serp->items[5]);
        $this->assertSame([
            ['rank_absolute' => 7, 'rank_group' => 1, 'type' => 'local_pack', 'domain' => '', 'url' => null, 'title' => 'Le Comptoir', 'name' => 'Le Comptoir'],
            ['rank_absolute' => 7, 'rank_group' => 2, 'type' => 'local_pack', 'domain' => '', 'url' => null, 'title' => 'Woodbuilder', 'name' => 'Woodbuilder'],
        ], [$serp->items[6], $serp->items[7]]);
        $this->assertSame([
            ['domain' => 'fashionshop.fr', 'url' => null],
            ['domain' => 'other.test', 'url' => 'https://other.test/a'],
        ], $serp->aiOverviewReferences);
    }

    public function test_hotels_pack_without_places_keeps_its_type(): void
    {
        Http::fakeSequence()->push($this->advanced([
            ['type' => 'hotels_pack', 'rank_group' => 1, 'rank_absolute' => 2, 'title' => 'Hôtels', 'items' => []],
        ]));
        $serp = app(DataForSeoProvider::class)->fetch('test-id');
        $this->assertSame(['hotels_pack'], array_column($serp->items, 'type'));
    }

    public function test_definitive_task_failure_throws_typed_exception(): void
    {
        Http::fakeSequence()->push($this->fixture('failed'));
        $this->expectException(SerpProviderException::class);
        $this->expectExceptionMessage('Task Not Found.');
        app(DataForSeoProvider::class)->fetch('missing');
    }

    public function test_registry_uses_the_container_and_tier_configuration(): void
    {
        $provider = new DataForSeoProvider(new DataForSeoClient);
        $this->app->instance(DataForSeoProvider::class, $provider);
        config(['monitoring.keyword_serp.providers' => ['daily' => 'dataforseo', 'weekly' => 'dataforseo']]);
        $registry = app(SerpProviderRegistry::class);
        $this->assertSame($provider, $registry->resolve('dataforseo'));
        $this->assertSame($provider, $registry->forTier('weekly'));
        $this->assertSame(['dataforseo'], $registry->configuredNames());
    }

    private function requests(int $count): array
    {
        return array_map(fn (int $id): array => [
            'tracked_keyword_id' => $id, 'keyword' => 'standing desk',
            'location_code' => 2840, 'language_code' => 'en', 'depth' => 20,
        ], range(1, $count));
    }

    private function advanced(array $items): array
    {
        return ['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [
            ['datetime' => '2026-11-15 08:00:00 +00:00', 'items' => $items],
        ]]]];
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/dataforseo/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    }
}
