<?php

namespace Tests\Feature\Logging;

use App\Logging\SecretRedactingFormatter;
use Illuminate\Support\Facades\Log;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\SlackWebhookHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RedactSecretsTest extends TestCase
{
    private const SECRET = 'fakeSlackSecret123';

    private const URL = 'https://hooks.slack.com/services/T0FAKE/B0FAKE/'.self::SECRET;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'up-log-');
        config([
            'logging.channels.single.path' => $this->file,
            'logging.channels.slack.url' => 'https://example.com/slack',
            'logging.channels.papertrail.handler_with' => ['host' => '127.0.0.1', 'port' => 514],
        ]);
        foreach (['stderr', 'json', 'serp'] as $channel) {
            config(["logging.channels.{$channel}.handler_with.stream" => $this->file]);
        }
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    #[DataProvider('writingChannelProvider')]
    public function test_message_context_exception_and_trace_are_masked(string $channel): void
    {
        config(['logging.channels.stack.channels' => ['single']]);

        Log::channel($channel)->error('Delivery to '.self::URL.' failed', [
            'error' => "first line\n".self::URL,
            'body' => json_encode(['url' => self::URL]),
            'exception' => new RuntimeException('outer '.self::URL, 0, new RuntimeException('inner '.self::URL)),
        ]);

        $line = file_get_contents($this->file);
        $this->assertStringContainsString('hooks.slack.com/services/***', $line);
        $this->assertStringContainsString('RuntimeException', $line);
        $this->assertStringNotContainsString(self::SECRET, $line);
    }

    public static function writingChannelProvider(): array
    {
        return [['single'], ['stack'], ['stderr'], ['json'], ['serp']];
    }

    public function test_every_channel_that_writes_is_covered(): void
    {
        $declared = array_keys((require config_path('logging.php'))['channels']);

        foreach (array_diff($declared, ['stack', 'null', 'emergency']) as $channel) {
            $handlers = Log::channel($channel)->getLogger()->getHandlers();

            $this->assertCount(1, $handlers, $channel);
            $this->assertInstanceOf(FormattableHandlerInterface::class, $handlers[0], $channel);
            $this->assertInstanceOf(SecretRedactingFormatter::class, $handlers[0]->getFormatter(), $channel);
            $this->assertNotInstanceOf(SecretRedactingFormatter::class, $handlers[0]->getFormatter()->getWrappedFormatter(), $channel);
        }
    }

    public function test_slack_attachments_are_masked_although_they_bypass_the_formatter(): void
    {
        $handler = Log::channel('slack')->getLogger()->getHandlers()[0];
        $this->assertInstanceOf(SlackWebhookHandler::class, $handler);

        $record = ($handler->popProcessor())($this->record('Delivery to '.self::URL.' failed', [
            'error' => self::URL,
            'exception' => new RuntimeException(self::URL),
        ]));
        $payload = json_encode($handler->getSlackRecord()->getSlackData($record), JSON_UNESCAPED_SLASHES);

        $this->assertStringNotContainsString(self::SECRET, $payload);
        $this->assertStringContainsString('Delivery to https://hooks.slack.com/services/*** failed', $payload);
        $this->assertStringContainsString('RuntimeException', $payload);
    }

    public function test_line_formats_are_unchanged_without_secret(): void
    {
        $records = [
            $this->record("Check \"done\"\nsecond line", ['url' => 'http://example.com:8080', 'email' => 'ops@example.com', 'n' => 1.0]),
            $this->record('Failed', ['exception' => new RuntimeException('boom')]),
        ];

        foreach ([new LineFormatter(null, 'Y-m-d H:i:s', true, true, true), new JsonFormatter, new JsonFormatter(JsonFormatter::BATCH_MODE_NEWLINES)] as $inner) {
            $formatter = new SecretRedactingFormatter($inner);

            $this->assertSame($inner->format($records[0]), $formatter->format($records[0]));
            $this->assertSame($inner->format($records[1]), $formatter->format($records[1]));
            $this->assertSame($inner->formatBatch($records), $formatter->formatBatch($records));
        }
    }

    public function test_batches_are_masked_and_stay_valid_json(): void
    {
        $batch = (new SecretRedactingFormatter(new JsonFormatter))->formatBatch([
            $this->record('GET "https://example.com/?apikey=fakeKey"'),
            $this->record(self::URL),
        ]);

        $decoded = json_decode($batch, true);
        $this->assertSame('GET "https://example.com/?apikey=***"', $decoded[0]['message']);
        $this->assertSame('https://hooks.slack.com/services/***', $decoded[1]['message']);
    }

    public function test_a_line_is_kept_when_the_masking_itself_fails(): void
    {
        $jit = ini_set('pcre.jit', '0');
        $limit = ini_set('pcre.backtrack_limit', '1');

        try {
            $line = (new SecretRedactingFormatter(new JsonFormatter))->format($this->record('Delivery failed for https://example.com/?key=x'));
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $limit);
        }

        $this->assertStringContainsString('Delivery failed', $line);
    }

    private function record(string $message, array $context = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable('2026-01-01 00:00:00'), 'testing', Level::Error, $message, $context);
    }
}
