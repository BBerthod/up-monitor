<?php

namespace App\Services\Tascinx;

use App\Exceptions\TascinxException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Thin HTTP client for Tascinx, authenticated by a service key.
 *
 * Deliberately dumb, like VikunjaClient: it knows the transport and nothing
 * about insights. Publishing policy belongs to the caller.
 *
 * TRANSPORT THIS CLASS ABSORBS
 * ────────────────────────────
 *  • GET /svc/whoami is plain JSON: {actor, scope, boards}.
 *
 *  • Everything else goes through the MCP connector, POST /mcp, served
 *    statelessly: each POST is one JSON-RPC `tools/call`, no `initialize`
 *    handshake, no session header, no MCP-Protocol-Version header (without it
 *    the server takes the request as a 2025-era call and serves it).
 *
 *  • /mcp answers 406 unless Accept lists BOTH application/json and
 *    text/event-stream, and 415 unless the body is application/json.
 *
 *  • The reply comes back as a Server-Sent Events stream, one
 *    `data: <json-rpc message>` line per message. Parsing also accepts a plain
 *    JSON body, in case the server ever switches to JSON responses.
 *
 *  • A tool failure is NOT an HTTP error: it is a 200 whose result carries
 *    `isError: true` and, in `structuredContent`, either {error: <code>} (bad
 *    input, `not_found`) or {rejected: [{code, …}]} (refused write:
 *    `forbidden`, `rate_limited` when the hourly write cap is reached…).
 */
class TascinxClient
{
    /** A key and a code are the only things worth echoing from an error body. */
    private const ERROR_CODE_PATTERN = '/^[A-Za-z0-9_.-]{1,64}$/';

    /**
     * Whether the integration is on and fully wired. The board id is part of it:
     * without it, there is nowhere to publish.
     */
    public function isConfigured(): bool
    {
        return (bool) config('tascinx.enabled')
            && $this->filled('tascinx.base_url')
            && $this->filled('tascinx.service_key')
            && $this->filled('tascinx.board_id');
    }

    /**
     * Who the service key is.
     *
     * @return array{actor: string, scope: string, boards: array<int, string>}
     */
    public function whoami(): array
    {
        $this->guard();

        try {
            $response = $this->http()->acceptJson()->get($this->url('/svc/whoami'));
        } catch (Throwable $e) {
            throw $this->transportFailure('whoami', $e);
        }

        if ($response->failed()) {
            throw $this->httpFailure('whoami', $response);
        }

        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Boards the key can read, each with `id`, `name`, `writable` and its
     * ordered `columns` (`id`, `name`, `role`, `position`).
     *
     * @return array<int, array<string, mixed>>
     */
    public function boards(): array
    {
        return $this->callTool('list_boards', [])['boards'] ?? [];
    }

    /**
     * Create an item. `$fields`: `title` (required), `body`, `priority`,
     * `due_at`, `column_id`. Replaying the same `$requestId` with the same
     * fields returns the same item instead of a duplicate.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed> At least `id`.
     */
    public function createItem(string $boardId, array $fields, string $requestId): array
    {
        $created = $this->callTool('create_item', array_merge($fields, [
            'board_id' => $boardId,
            'request_id' => $requestId,
        ]));

        // The tool names it `item_id`; every other read of an item calls it `id`.
        return ['id' => $created['item_id'] ?? null] + $created;
    }

    /**
     * @return array<string, mixed>|null Null when the item no longer exists (or
     *                                   is out of the key's reach — Tascinx does not tell the two apart).
     */
    public function getItem(string $itemId): ?array
    {
        try {
            return $this->callTool('get_item', ['item_id' => $itemId])['item'] ?? null;
        } catch (TascinxException $e) {
            // A card deleted by hand is an expected outcome: the caller closes
            // its link instead of retrying forever.
            if ($e->errorCode() === 'not_found') {
                return null;
            }

            throw $e;
        }
    }

    /**
     * The to-do column of a board: the first live column with the `none` role,
     * in board order. This is the rule the server applies itself when
     * `create_item` gets no `column_id` (reads.ts `toDoColumn`).
     *
     * @return string|null Null when the board is not readable by the key, or has no such column.
     */
    public function todoColumnId(string $boardId): ?string
    {
        $board = collect($this->boards())
            ->first(fn (array $b): bool => strcasecmp((string) ($b['id'] ?? ''), $boardId) === 0);

        $columns = collect($board['columns'] ?? [])
            ->filter(fn (mixed $c): bool => is_array($c) && ($c['role'] ?? null) === 'none' && is_string($c['id'] ?? null) && $c['id'] !== '')
            ->sortBy(fn (array $c): int => (int) ($c['position'] ?? 0));

        $first = $columns->first();

        return $first['id'] ?? null;
    }

    /**
     * Create a `projet: …`, `sphère: …` or `orca: …` label on a board. Replaying
     * the same name is harmless: Tascinx answers `created: false` with the
     * existing label instead of writing a second one.
     *
     * @return array<string, mixed>
     */
    public function createLabel(string $boardId, string $name, string $requestId): array
    {
        return $this->callTool('create_label', [
            'board_id' => $boardId,
            'name' => $name,
            'request_id' => $requestId,
        ]);
    }

    /**
     * Set existing labels, by name, on an item of the key's own.
     *
     * @param  array<int, string>  $names
     */
    public function setLabels(string $itemId, array $names, string $requestId): void
    {
        $this->callTool('set_labels', [
            'item_id' => $itemId,
            'labels' => array_values($names),
            'request_id' => $requestId,
        ]);
    }

    public function moveItem(string $itemId, string $columnId, string $requestId): void
    {
        $this->callTool('move_item', [
            'item_id' => $itemId,
            'column_id' => $columnId,
            'request_id' => $requestId,
        ]);
    }

    public function comment(string $itemId, string $body, string $requestId): void
    {
        $this->callTool('comment', [
            'item_id' => $itemId,
            'body' => $body,
            'request_id' => $requestId,
        ]);
    }

    // -------------------------------------------------------------------------
    // Transport
    // -------------------------------------------------------------------------

    /**
     * One MCP tool call; returns the tool's structured result.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     *
     * @throws TascinxException
     */
    private function callTool(string $tool, array $arguments): array
    {
        $this->guard();

        // Stateless server: every POST stands alone, so a constant id is enough
        // to pick our reply out of the stream.
        $payload = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            // An empty PHP array would encode as [], and the schemas want an object.
            'params' => ['name' => $tool, 'arguments' => (object) $arguments],
        ];

        try {
            $response = $this->http()
                ->accept('application/json, text/event-stream')
                ->asJson()
                ->post($this->url('/mcp'), $payload);
        } catch (Throwable $e) {
            throw $this->transportFailure($tool, $e);
        }

        if ($response->failed()) {
            throw $this->httpFailure($tool, $response);
        }

        $message = $this->replyMessage($response, 1);

        if ($message === null) {
            throw new TascinxException("Tascinx {$tool} returned no JSON-RPC reply", $response->status());
        }

        if (isset($message['error'])) {
            // Protocol-level error (unknown tool, malformed call): only the numeric code is kept.
            $rpcCode = is_int($message['error']['code'] ?? null) ? $message['error']['code'] : 'unknown';

            throw new TascinxException("Tascinx {$tool} failed with JSON-RPC error {$rpcCode}", $response->status());
        }

        $result = is_array($message['result'] ?? null) ? $message['result'] : [];
        $data = $this->structuredContent($result);

        if (($result['isError'] ?? false) === true) {
            $code = $this->safeCode($data['error'] ?? $data['rejected'][0]['code'] ?? null);

            throw new TascinxException(
                "Tascinx {$tool} refused: ".($code ?? 'unknown error'),
                $response->status(),
                errorCode: $code,
                rateLimited: $code === 'rate_limited',
            );
        }

        return $data;
    }

    /**
     * The JSON-RPC message answering `$id`, from an SSE stream or a JSON body.
     *
     * @return array<string, mixed>|null
     */
    private function replyMessage(Response $response, int $id): ?array
    {
        if (! str_contains((string) $response->header('Content-Type'), 'text/event-stream')) {
            $decoded = $response->json();

            return is_array($decoded) && ($decoded['id'] ?? null) === $id ? $decoded : null;
        }

        // The server serialises each message on a single `data:` line, so events
        // never need multi-line reassembly. Other events (notifications, keep-alive
        // comments) are skipped by matching the reply id.
        foreach (preg_split('/\r?\n/', $response->body()) ?: [] as $line) {
            if (! str_starts_with($line, 'data:')) {
                continue;
            }

            $decoded = json_decode(trim(substr($line, 5)), true);

            if (is_array($decoded) && ($decoded['id'] ?? null) === $id) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * The tool's structured result. Tascinx sends it both as `structuredContent`
     * and as JSON text in `content`; the text is the fallback.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function structuredContent(array $result): array
    {
        if (is_array($result['structuredContent'] ?? null)) {
            return $result['structuredContent'];
        }

        $decoded = json_decode((string) ($result['content'][0]['text'] ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function httpFailure(string $what, Response $response): TascinxException
    {
        $code = $this->safeCode($response->json('error'));

        return new TascinxException(
            "Tascinx {$what} returned HTTP {$response->status()}".($code !== null ? " ({$code})" : ''),
            $response->status(),
            errorCode: $code,
            rateLimited: $response->status() === 429 || $code === 'rate_limited',
        );
    }

    private function transportFailure(string $what, Throwable $e): TascinxException
    {
        // The underlying message names the URL; only the failure kind is kept.
        $kind = $e instanceof ConnectionException ? 'connection error' : class_basename($e);

        return new TascinxException("Tascinx {$what} failed: {$kind}", 0, $e);
    }

    /** An error code fit for a message: a short identifier, never free text from a body. */
    private function safeCode(mixed $code): ?string
    {
        return is_string($code) && preg_match(self::ERROR_CODE_PATTERN, $code) === 1 ? $code : null;
    }

    private function guard(): void
    {
        if (! $this->isConfigured()) {
            throw new TascinxException('Tascinx integration is disabled or incomplete');
        }
    }

    private function filled(string $key): bool
    {
        $value = config($key);

        return is_scalar($value) && (string) $value !== '';
    }

    private function url(string $path): string
    {
        return rtrim((string) config('tascinx.base_url'), '/').$path;
    }

    private function http(): PendingRequest
    {
        // No Accept here: each route sets its own, and a second accept() would
        // add a header instead of replacing it.
        return Http::withToken((string) config('tascinx.service_key'))
            ->timeout((int) config('tascinx.timeout', 10))
            // One retry, and only for a transient failure: a dropped connection or
            // a 5xx. A 4xx will not get better, and a 429 or a `rate_limited`
            // refusal must be waited out, not hammered.
            ->retry(2, 200, fn (Throwable $e): bool => $e instanceof ConnectionException
                || ($e instanceof RequestException && $e->response->serverError()), throw: false);
    }
}
