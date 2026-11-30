<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TascinxDoctorCommandTest extends TestCase
{
    private const KEY = 'test-service-key';

    private const BASE_URL = 'https://tascinx.example.com';

    private const BOARD = '01990000-0000-7000-8000-0000000000b1';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('tascinx.enabled', true);
        config()->set('tascinx.base_url', self::BASE_URL);
        config()->set('tascinx.service_key', self::KEY);
        config()->set('tascinx.board_id', self::BOARD);
    }

    /**
     * whoami as plain JSON, list_boards as the SSE-wrapped tool result the
     * server really sends.
     *
     * @param  array<int, array<string, mixed>>  $boards
     * @param  array<int, string>  $keyBoards
     */
    private function fakeTascinx(array $boards, array $keyBoards = [self::BOARD]): void
    {
        $data = ['boards' => $boards];
        $message = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => ['content' => [['type' => 'text', 'text' => json_encode($data)]], 'structuredContent' => $data],
        ];

        Http::fake([
            'tascinx.example.com/svc/whoami' => Http::response(['actor' => 'svc:up', 'scope' => 'svc', 'boards' => $keyBoards]),
            'tascinx.example.com/mcp' => Http::response(
                'event: message'."\n".'data: '.json_encode($message)."\n\n",
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
        ]);
    }

    /** @return array<string, mixed> */
    private function board(bool $writable = true, array $roles = ['none', 'doing', 'done']): array
    {
        return [
            'id' => self::BOARD,
            'name' => 'Up',
            'source' => 'local',
            'writable' => $writable,
            'columns' => array_map(fn (string $role, int $n): array => [
                'id' => sprintf('01990000-0000-7000-8000-0000000000c%d', $n),
                'name' => "Column {$n}",
                'role' => $role,
                'position' => "a{$n}",
            ], $roles, array_keys($roles)),
        ];
    }

    /** @return array{0: int, 1: string} */
    private function doctor(): array
    {
        $code = Artisan::call('tascinx:doctor');
        $output = Artisan::output();

        $this->assertStringNotContainsString(self::KEY, $output);
        $this->assertStringNotContainsString(self::BASE_URL, $output);
        $this->assertStringNotContainsString('tascinx.example.com', $output);

        return [$code, $output];
    }

    public function test_it_names_the_missing_variables_and_fails_when_not_configured(): void
    {
        Http::fake();
        config()->set('tascinx.enabled', false);
        config()->set('tascinx.board_id', null);

        [$code, $output] = $this->doctor();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('TASCINX_ENABLED', $output);
        $this->assertStringContainsString('TASCINX_BOARD_ID', $output);
        $this->assertStringNotContainsString('TASCINX_SERVICE_KEY', $output);
        $this->assertStringNotContainsString('TASCINX_BASE_URL', $output);
        Http::assertNothingSent();
    }

    public function test_it_succeeds_on_a_writable_board_with_a_done_column(): void
    {
        $this->fakeTascinx([$this->board()]);

        [$code, $output] = $this->doctor();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('svc:up', $output);
        $this->assertStringContainsString('1 on this key', $output);
        $this->assertStringContainsString('writable : yes', $output);
        $this->assertStringContainsString('(done)', $output);
    }

    public function test_it_fails_when_the_board_is_not_on_the_key(): void
    {
        $this->fakeTascinx([], []);

        [$code, $output] = $this->doctor();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('not on this key', $output);
    }

    public function test_it_fails_when_the_board_is_hidden_from_the_connector(): void
    {
        $this->fakeTascinx([]);

        [$code, $output] = $this->doctor();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('hidden from the connector', $output);
    }

    public function test_it_fails_when_the_board_is_read_only(): void
    {
        $this->fakeTascinx([$this->board(writable: false)]);

        [$code, $output] = $this->doctor();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('not write', $output);
    }

    public function test_it_fails_when_the_board_has_no_done_column(): void
    {
        $this->fakeTascinx([$this->board(roles: ['none', 'doing'])]);

        [$code, $output] = $this->doctor();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('no column with role « done »', $output);
    }

    public function test_it_fails_when_tascinx_refuses_the_key(): void
    {
        Http::fake(['*' => Http::response(['error' => 'unauthorized'], 401)]);

        [$code, $output] = $this->doctor();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('401', $output);
    }
}
