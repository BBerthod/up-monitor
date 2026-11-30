<?php

namespace Tests\Unit\Services\Ingest;

use App\Services\Ingest\IngestFingerprinter;
use PHPUnit\Framework\TestCase;

class IngestFingerprinterTest extends TestCase
{
    private IngestFingerprinter $fingerprinter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fingerprinter = new IngestFingerprinter;
    }

    private function fp(string $message, string $type = 'log', string $level = 'error', ?array $context = null, int $source = 1): string
    {
        return $this->fingerprinter->fingerprint($source, $type, $level, $message, $context);
    }

    public function test_repeated_view_suffixes_collapse_to_one(): void
    {
        $one = 'This cache store does not support tagging. (View: /var/www/resources/views/footer.blade.php)';
        $three = $one.' (View: /var/www/resources/views/footer.blade.php) (View: /var/www/resources/views/footer.blade.php)';

        $this->assertSame(
            'This cache store does not support tagging. (View: /var/www/resources/views/footer.blade.php)',
            $this->fingerprinter->normalize($three)
        );
        $this->assertSame($this->fp($one), $this->fp($three));
    }

    public function test_sql_differences_do_not_change_the_fingerprint(): void
    {
        $de = 'SQLSTATE[HY000] [2002] Connection refused (Connection: mysql, SQL: select * from `brands` where `locale` = de and `id` = 12)';
        $fr = 'SQLSTATE[HY000] [2002] Connection refused (Connection: mysql, SQL: select * from `brands` where `locale` = fr limit 5)';

        $this->assertSame('SQLSTATE[HY000] [2002] Connection refused', $this->fingerprinter->normalize($de));
        $this->assertSame($this->fp($de), $this->fp($fr));
    }

    public function test_different_driver_error_codes_stay_apart(): void
    {
        $this->assertNotSame(
            $this->fp('SQLSTATE[HY000] [2002] Connection refused'),
            $this->fp('SQLSTATE[HY000] [1045] Access denied')
        );
    }

    public function test_identical_messages_share_a_fingerprint(): void
    {
        $this->assertSame($this->fp('Amazon API Error: SearchProducts'), $this->fp('Amazon API Error: SearchProducts'));
    }

    public function test_wordpress_fatal_ignores_line_numbers_and_stack_trace(): void
    {
        $a = "PHP Fatal error: Uncaught Error: Call to undefined function foo() in /var/www/wp-content/plugins/x/file.php:284\nStack trace:\n#0 /var/www/a.php(12): bar()\n#1 {main}";
        $b = "PHP Fatal error: Uncaught Error: Call to undefined function foo() in /var/www/wp-content/plugins/x/file.php:301\nStack trace:\n#0 /var/www/zzz.php(99): baz()\n#1 {main}";
        $inline = 'PHP Fatal error: Uncaught Error: Call to undefined function foo() in /var/www/wp-content/plugins/x/file.php:284 Stack trace: #0 {main}';

        $this->assertSame($this->fp($a), $this->fp($b));
        $this->assertSame($this->fp($a), $this->fp($inline));
    }

    public function test_values_ids_and_tokens_become_placeholders(): void
    {
        $normalized = $this->fingerprinter->normalize(
            "Order 4521 failed for 'john@example.com' id 3f2504e0-4f89-11d3-9a0c-0305e82c3301 hash deadbeef12 token ABCDEFGHIJKLMNOPQRST1234"
        );

        $this->assertSame('Order <num> failed for <str> id <uuid> hash <hex> token <token>', $normalized);
    }

    public function test_type_level_exception_class_and_source_separate_fingerprints(): void
    {
        $base = $this->fp('Boom');

        $this->assertNotSame($base, $this->fp('Boom', 'job_failed'));
        $this->assertNotSame($base, $this->fp('Boom', 'log', 'critical'));
        $this->assertNotSame($base, $this->fp('Boom', source: 2));
        $this->assertNotSame($base, $this->fp('Boom', context: ['exception' => ['class' => 'RuntimeException']]));
        $this->assertSame(
            $this->fp('Boom', context: ['exception' => ['class' => 'RuntimeException'], 'url' => '/a']),
            $this->fp('Boom', context: ['exception' => ['class' => 'RuntimeException'], 'url' => '/b'])
        );
    }

    public function test_summarize_keeps_values_but_drops_sql_stack_trace_and_repeated_views(): void
    {
        $this->assertSame(
            'Undefined array key "description" (View: /v/footer.blade.php)',
            $this->fingerprinter->summarize('Undefined array key "description" (Connection: mysql, SQL: select * from `brands` where `locale` = de) (View: /v/footer.blade.php) (View: /v/a.blade.php) (View: /v/b.blade.php)')
        );

        $this->assertSame(
            'Uncaught Error: Call to undefined function foo() in /var/www/file.php:284',
            $this->fingerprinter->summarize("Uncaught Error: Call to undefined function foo() in /var/www/file.php:284\nStack trace:\n#0 {main}")
        );

        $this->assertSame('Class "App\Foo" not found', $this->fingerprinter->summarize('Class "App\Foo" not found'));
        $this->assertSame(500, mb_strlen($this->fingerprinter->summarize(str_repeat('a ', 400))));
    }

    public function test_normalized_message_is_truncated(): void
    {
        $this->assertLessThanOrEqual(500, mb_strlen($this->fingerprinter->normalize(str_repeat('word ', 300))));
    }
}
