<?php

namespace Tests\Feature\Services\Tascinx;

use App\Exceptions\TascinxException;
use App\Services\Tascinx\TascinxClient;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Replies are shaped like the real server's: /mcp answers a Server-Sent Events
 * stream carrying one JSON-RPC message, whose result holds the tool data both
 * in `structuredContent` and as JSON text in `content`.
 */
class TascinxClientTest extends TestCase
{
    private const KEY = 'test-service-key';

    private const BOARD = '01990000-0000-7000-8000-0000000000b1';

    private const ITEM = '01990000-0000-7000-8000-0000000000a1';

    private const COLUMN = '01990000-0000-7000-8000-0000000000c1';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('tascinx.enabled', true);
        config()->set('tascinx.base_url', 'https://tascinx.example.com');
        config()->set('tascinx.service_key', self::KEY);
        config()->set('tascinx.board_id', self::BOARD);
        config()->set('tascinx.timeout', 10);
    }

    private function client(): TascinxClient
    {
        return app(TascinxClient::class);
    }

    /** A JSON-RPC message the way the server streams it. */
    private function sse(array $message): PromiseInterface
    {
        return Http::response(
            'event: message'."\n".'data: '.json_encode($message)."\n\n",
            200,
            ['Content-Type' => 'text/event-stream'],
        );
    }

    private function tool(array $data, bool $isError = false): PromiseInterface
    {
        return $this->sse([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'content' => [['type' => 'text', 'text' => json_encode($data)]],
                'structuredContent' => $data,
            ] + ($isError ? ['isError' => true] : []),
        ]);
    }

    private function rejected(string $code): PromiseInterface
    {
        return $this->tool(['rejected' => [[
            'op_id' => '01990000-0000-7000-8000-0000000000d1',
            'code' => $code,
            'detail' => 'refused',
        ]]], true);
    }

    /** The JSON-RPC body as sent on the wire (data() hands back the unencoded payload). */
    private static function rpc(Request $request): array
    {
        return json_decode($request->body(), true);
    }

    private function catch(Closure $call): TascinxException
    {
        try {
            $call();
        } catch (TascinxException $e) {
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());

            return $e;
        }

        $this->fail('Expected a TascinxException.');
    }

    // -------------------------------------------------------------------------
    // Configuration
    // -------------------------------------------------------------------------

    public static function missingSettings(): array
    {
        return [
            'disabled' => ['tascinx.enabled', false],
            'no base url' => ['tascinx.base_url', null],
            'no service key' => ['tascinx.service_key', ''],
            'no board' => ['tascinx.board_id', null],
        ];
    }

    #[DataProvider('missingSettings')]
    public function test_it_is_not_configured_and_sends_nothing_when_a_setting_is_missing(string $key, mixed $value): void
    {
        Http::fake();
        config()->set($key, $value);

        $this->assertFalse($this->client()->isConfigured());
        $this->catch(fn () => $this->client()->whoami());
        $this->catch(fn () => $this->client()->boards());
        $this->catch(fn () => $this->client()->createItem(self::BOARD, ['title' => 'x'], 'up-request-0001'));

        Http::assertNothingSent();
    }

    public function test_it_is_configured_when_every_setting_is_filled(): void
    {
        $this->assertTrue($this->client()->isConfigured());
    }

    // -------------------------------------------------------------------------
    // Requests
    // -------------------------------------------------------------------------

    public function test_whoami_reads_the_service_route_with_the_bearer_key(): void
    {
        Http::fake(['tascinx.example.com/svc/whoami' => Http::response([
            'actor' => 'svc:up',
            'scope' => 'svc',
            'boards' => [self::BOARD],
        ])]);

        $whoami = $this->client()->whoami();

        $this->assertSame(['actor' => 'svc:up', 'scope' => 'svc', 'boards' => [self::BOARD]], $whoami);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'GET'
            && $r->url() === 'https://tascinx.example.com/svc/whoami'
            && $r->hasHeader('Authorization', 'Bearer '.self::KEY)
            && $r->header('Accept') === ['application/json']);
    }

    public function test_boards_calls_list_boards_over_mcp_with_the_transport_headers(): void
    {
        $board = [
            'id' => self::BOARD,
            'name' => 'Up',
            'source' => 'local',
            'writable' => true,
            'columns' => [['id' => self::COLUMN, 'name' => 'À faire', 'role' => 'none', 'position' => 'a0']],
        ];
        Http::fake(['tascinx.example.com/mcp' => $this->tool(['boards' => [$board]])]);

        $this->assertSame([$board], $this->client()->boards());

        Http::assertSent(function (Request $r): bool {
            $rpc = self::rpc($r);

            return $r->method() === 'POST'
                && $r->url() === 'https://tascinx.example.com/mcp'
                && $r->hasHeader('Authorization', 'Bearer '.self::KEY)
                // The server answers 406 unless both media types are accepted.
                && $r->header('Accept') === ['application/json, text/event-stream']
                && $r->isJson()
                && $rpc['jsonrpc'] === '2.0'
                && $rpc['method'] === 'tools/call'
                && $rpc['params']['name'] === 'list_boards'
                // Sent as an object: the schema is a strict empty object.
                && str_contains($r->body(), '"arguments":{}');
        });
    }

    public function test_create_item_sends_the_fields_with_the_board_and_the_request_id(): void
    {
        Http::fake(['tascinx.example.com/mcp' => $this->tool([
            'item_id' => self::ITEM,
            'column_id' => self::COLUMN,
            'position' => 'a0',
            'version' => 1,
        ])]);

        $item = $this->client()->createItem(self::BOARD, ['title' => 'Site down', 'body' => 'Details', 'priority' => 2], 'up-request-0001');

        $this->assertSame(self::ITEM, $item['id']);
        Http::assertSent(fn (Request $r): bool => self::rpc($r)['params']['name'] === 'create_item'
            && self::rpc($r)['params']['arguments'] === [
                'title' => 'Site down',
                'body' => 'Details',
                'priority' => 2,
                'board_id' => self::BOARD,
                'request_id' => 'up-request-0001',
            ]);
    }

    public function test_create_item_returns_the_id_of_a_replayed_call(): void
    {
        Http::fake(['tascinx.example.com/mcp' => $this->tool(['item_id' => self::ITEM, 'duplicate' => true])]);

        $item = $this->client()->createItem(self::BOARD, ['title' => 'Site down'], 'up-request-0001');

        $this->assertSame(self::ITEM, $item['id']);
        $this->assertTrue($item['duplicate']);
    }

    public function test_move_item_and_comment_send_their_arguments(): void
    {
        Http::fake(['tascinx.example.com/mcp' => $this->tool(['item_id' => self::ITEM])]);

        $this->client()->moveItem(self::ITEM, self::COLUMN, 'up-move-0001');
        $this->client()->comment(self::ITEM, 'Resolved.', 'up-comment-0001');

        Http::assertSent(fn (Request $r): bool => self::rpc($r)['params']['name'] === 'move_item'
            && self::rpc($r)['params']['arguments'] === ['item_id' => self::ITEM, 'column_id' => self::COLUMN, 'request_id' => 'up-move-0001']);
        Http::assertSent(fn (Request $r): bool => self::rpc($r)['params']['name'] === 'comment'
            && self::rpc($r)['params']['arguments'] === ['item_id' => self::ITEM, 'body' => 'Resolved.', 'request_id' => 'up-comment-0001']);
    }

    public function test_create_label_and_set_labels_send_their_arguments(): void
    {
        Http::fake(['tascinx.example.com/mcp' => $this->tool(['created' => true, 'label' => ['name' => 'projet: up']])]);

        $label = $this->client()->createLabel(self::BOARD, 'projet: up', 'up-label-0001');
        $this->client()->setLabels(self::ITEM, ['projet: up', 'sphère: radiank'], 'up-labels-0001');

        $this->assertTrue($label['created']);
        Http::assertSent(fn (Request $r): bool => self::rpc($r)['params']['name'] === 'create_label'
            && self::rpc($r)['params']['arguments'] === ['board_id' => self::BOARD, 'name' => 'projet: up', 'request_id' => 'up-label-0001']);
        Http::assertSent(fn (Request $r): bool => self::rpc($r)['params']['name'] === 'set_labels'
            && self::rpc($r)['params']['arguments'] === ['item_id' => self::ITEM, 'labels' => ['projet: up', 'sphère: radiank'], 'request_id' => 'up-labels-0001']);
    }

    public function test_todo_column_id_is_the_first_none_column_in_board_order(): void
    {
        Http::fake(['tascinx.example.com/mcp' => $this->tool(['boards' => [
            ['id' => '01990000-0000-7000-8000-0000000000b9', 'columns' => [['id' => 'other', 'role' => 'none', 'position' => 1]]],
            ['id' => strtoupper(self::BOARD), 'columns' => [
                ['id' => 'doing-col', 'role' => 'doing', 'position' => 0],
                ['id' => 'second-todo', 'role' => 'none', 'position' => 20],
                ['id' => self::COLUMN, 'role' => 'none', 'position' => 10],
                ['id' => 'done-col', 'role' => 'done', 'position' => 30],
            ]],
        ]])]);

        $this->assertSame(self::COLUMN, $this->client()->todoColumnId(self::BOARD));
    }

    public function test_todo_column_id_is_null_for_an_unknown_board_or_one_without_a_none_column(): void
    {
        Http::fake(['tascinx.example.com/mcp' => $this->tool(['boards' => [
            ['id' => self::BOARD, 'columns' => [['id' => 'done-col', 'role' => 'done', 'position' => 0]]],
        ]])]);

        $this->assertNull($this->client()->todoColumnId(self::BOARD));
        $this->assertNull($this->client()->todoColumnId('01990000-0000-7000-8000-0000000000b8'));
    }

    public function test_get_item_returns_the_item(): void
    {
        Http::fake(['tascinx.example.com/mcp' => $this->tool(['item' => [
            'id' => self::ITEM,
            'board_id' => self::BOARD,
            'column_id' => self::COLUMN,
            'done_at' => null,
            'archived_at' => null,
        ]])]);

        $item = $this->client()->getItem(self::ITEM);

        $this->assertSame(self::ITEM, $item['id']);
        $this->assertNull($item['done_at']);
        Http::assertSent(fn (Request $r): bool => self::rpc($r)['params']['name'] === 'get_item'
            && self::rpc($r)['params']['arguments'] === ['item_id' => self::ITEM]);
    }

    public function test_it_also_reads_a_plain_json_reply(): void
    {
        Http::fake(['tascinx.example.com/mcp' => Http::response([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => ['content' => [['type' => 'text', 'text' => json_encode(['item' => ['id' => self::ITEM]])]]],
        ])]);

        $this->assertSame(self::ITEM, $this->client()->getItem(self::ITEM)['id']);
    }

    // -------------------------------------------------------------------------
    // Errors
    // -------------------------------------------------------------------------

    public function test_get_item_returns_null_when_the_item_is_not_found(): void
    {
        Http::fake(['tascinx.example.com/mcp' => $this->tool(['error' => 'not_found', 'detail' => 'item not found'], true)]);

        $this->assertNull($this->client()->getItem(self::ITEM));
    }

    public function test_get_item_throws_on_any_other_tool_error(): void
    {
        Http::fake(['tascinx.example.com/mcp' => $this->tool(['error' => 'internal_error'], true)]);

        $e = $this->catch(fn () => $this->client()->getItem(self::ITEM));

        $this->assertSame('internal_error', $e->errorCode());
        $this->assertFalse($e->isRateLimited());
    }

    public function test_a_refused_write_carries_the_rejection_code(): void
    {
        Http::fake(['tascinx.example.com/mcp' => $this->rejected('forbidden')]);

        $e = $this->catch(fn () => $this->client()->comment(self::ITEM, 'Hi', 'up-comment-0001'));

        $this->assertSame('forbidden', $e->errorCode());
        $this->assertFalse($e->isRateLimited());
    }

    public function test_an_unauthorized_key_throws_without_leaking_it(): void
    {
        Http::fake(['*' => Http::response(['error' => 'unauthorized'], 401)]);

        $e = $this->catch(fn () => $this->client()->whoami());

        $this->assertSame(401, $e->getCode());
        $this->assertSame('unauthorized', $e->errorCode());
        $this->assertFalse($e->isRateLimited());
        Http::assertSentCount(1);
    }

    public function test_a_429_is_rate_limited_and_not_retried(): void
    {
        Http::fake(['*' => Http::response(['error' => 'rate_limited', 'retry_after_seconds' => 30], 429, ['Retry-After' => '30'])]);

        $e = $this->catch(fn () => $this->client()->boards());

        $this->assertTrue($e->isRateLimited());
        Http::assertSentCount(1);
    }

    public function test_a_rate_limited_tool_refusal_is_rate_limited_and_not_retried(): void
    {
        Http::fake(['*' => $this->rejected('rate_limited')]);

        $e = $this->catch(fn () => $this->client()->createItem(self::BOARD, ['title' => 'x'], 'up-request-0001'));

        $this->assertTrue($e->isRateLimited());
        $this->assertSame('rate_limited', $e->errorCode());
        Http::assertSentCount(1);
    }

    public function test_a_server_error_is_retried_once_then_throws(): void
    {
        Http::fake(['*' => Http::response('<html>upstream down, key '.self::KEY.'</html>', 503)]);

        $e = $this->catch(fn () => $this->client()->boards());

        $this->assertSame(503, $e->getCode());
        $this->assertNull($e->errorCode());
        // The body is never copied into the message.
        $this->assertStringNotContainsString('upstream', $e->getMessage());
        Http::assertSentCount(2);
    }

    public function test_a_server_error_followed_by_a_success_recovers(): void
    {
        Http::fakeSequence()
            ->push('down', 502)
            ->pushResponse($this->tool(['boards' => []]));

        $this->assertSame([], $this->client()->boards());
        Http::assertSentCount(2);
    }

    public function test_a_connection_error_is_retried_once_then_throws(): void
    {
        Http::fake(['*' => Http::failedConnection('cURL error 7 for https://tascinx.example.com/mcp')]);

        $e = $this->catch(fn () => $this->client()->boards());

        $this->assertSame(0, $e->getCode());
        $this->assertStringNotContainsString('tascinx.example.com', $e->getMessage());
        Http::assertSentCount(2);
    }

    public function test_a_json_rpc_error_throws(): void
    {
        Http::fake(['*' => $this->sse(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => 'Tool claim not found']])]);

        $e = $this->catch(fn () => $this->client()->boards());

        $this->assertStringContainsString('-32602', $e->getMessage());
        $this->assertStringNotContainsString('claim', $e->getMessage());
    }
}
