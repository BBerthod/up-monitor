<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Contracts\Queue\ShouldQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

/**
 * A 10-minute collection must delay neither a check nor an alert: the queues that carry
 * them have their own workers, and no long job may be sent to these queues.
 */
class SurveillanceQueuesTest extends TestCase
{
    private const SURVEILLANCE_QUEUES = ['monitors', 'notifications'];

    /** Longest time a surveillance worker may be held by one job. */
    private const MAX_TIMEOUT_SECONDS = 120;

    /** Bulk work, whatever its timeout: one run fans out hundreds of these jobs. */
    private const BULK_PREFIXES = ['Collect', 'Detect', 'Prune', 'Sync'];

    #[DataProvider('queuedClasses')]
    public function test_no_long_job_is_sent_to_a_surveillance_queue(string $class): void
    {
        $surveillance = array_intersect(self::queuesOf($class), self::SURVEILLANCE_QUEUES);

        if ($surveillance === []) {
            $this->addToAssertionCount(1);

            return;
        }

        $reflection = new ReflectionClass($class);
        $queue = implode(', ', $surveillance);
        $timeout = $reflection->getDefaultProperties()['timeout'] ?? 60;

        $this->assertLessThanOrEqual(self::MAX_TIMEOUT_SECONDS, $timeout, "{$class} may hold the {$queue} queue for {$timeout} s.");

        foreach (self::BULK_PREFIXES as $prefix) {
            $this->assertStringStartsNotWith($prefix, $reflection->getShortName(), "{$class} is bulk work on the {$queue} queue.");
        }
    }

    public function test_each_surveillance_queue_has_a_worker_that_serves_nothing_else(): void
    {
        $programs = parse_ini_file(dirname(__DIR__, 2).'/docker/supervisor/app.conf', true, INI_SCANNER_RAW);
        $commands = array_column($programs, 'command');
        $compose = file_get_contents(dirname(__DIR__, 2).'/docker-compose.yml');
        preg_match_all('/command: (.*queue:work.*)/', $compose, $matches);

        foreach (['supervisor' => $commands, 'compose' => $matches[1]] as $source => $list) {
            $served = [];
            foreach ($list as $command) {
                if (preg_match('/--queue=(\S+)/', $command, $match)) {
                    $served[] = $match[1];
                }
            }

            sort($served);
            $this->assertSame(['default', 'lighthouse', 'monitors', 'notifications', 'warming'], $served, $source);
        }
    }

    /** Mails sent from a job are queued too: on the default queue they would wait for the collections. */
    public function test_queued_mails_travel_with_the_alerts(): void
    {
        foreach (array_keys(self::queuedClasses()) as $class) {
            if (str_starts_with($class, 'App\\Notifications\\')) {
                $this->assertSame(['notifications'], self::queuesOf($class), $class);
            }
        }
    }

    /** @return array<class-string, array{class-string}> */
    public static function queuedClasses(): array
    {
        $app = dirname(__DIR__, 2).'/app';
        $classes = [];

        foreach (Finder::create()->files()->name('*.php')->in($app)->sortByName() as $file) {
            $class = 'App\\'.str_replace('/', '\\', substr($file->getRelativePathname(), 0, -4));

            if (str_contains($file->getContents(), 'ShouldQueue') || str_starts_with($class, 'App\\Jobs\\')) {
                $reflection = new ReflectionClass($class);

                if ($reflection->isInstantiable() && $reflection->implementsInterface(ShouldQueue::class)) {
                    $classes[$class] = [$class];
                }
            }
        }

        return $classes;
    }

    /**
     * Every queue named in the class, chains and batches included, else its parent's.
     *
     * @return list<string>
     */
    private static function queuesOf(string $class): array
    {
        for ($current = new ReflectionClass($class); $current && $current->isUserDefined(); $current = $current->getParentClass()) {
            preg_match_all(
                '/(?:onQueue\(|\$queue\s*=\s*)[\'"](\w+)[\'"]/',
                file_get_contents($current->getFileName()),
                $matches,
            );

            if ($matches[1] !== []) {
                return array_values(array_unique($matches[1]));
            }
        }

        return ['default'];
    }
}
