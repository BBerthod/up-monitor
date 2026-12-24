<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * After a host reboot the container can start before its database. A queue worker
 * started directly dies at boot, exhausts startretries and stays FATAL.
 */
class SupervisorWorkersTest extends TestCase
{
    private const WAIT_SCRIPT = '/usr/local/bin/wait-for-dependencies.sh';

    public function test_every_queue_worker_waits_for_its_dependencies_and_restarts(): void
    {
        $programs = parse_ini_file(
            dirname(__DIR__, 2).'/docker/supervisor/app.conf',
            true,
            INI_SCANNER_RAW,
        );

        $workers = array_filter(
            $programs,
            fn (array $program): bool => str_contains($program['command'], 'queue:work'),
        );

        $this->assertSame(
            ['program:queue-worker', 'program:notification-worker', 'program:background-worker', 'program:warming-worker', 'program:lighthouse-worker'],
            array_keys($workers),
        );

        foreach ($workers as $name => $program) {
            $this->assertStringStartsWith(self::WAIT_SCRIPT.' php ', $program['command'], $name);
            $this->assertSame('true', $program['autorestart'], $name);
        }
    }

    public function test_the_image_ships_the_wait_script_as_an_executable(): void
    {
        $dockerfile = file_get_contents(dirname(__DIR__, 2).'/Dockerfile');

        $this->assertStringContainsString(
            'COPY docker/entrypoint/wait-for-dependencies.sh '.self::WAIT_SCRIPT,
            $dockerfile,
        );
        $this->assertMatchesRegularExpression(
            '#RUN chmod \+x .*'.preg_quote(self::WAIT_SCRIPT, '#').'#',
            $dockerfile,
        );
    }
}
