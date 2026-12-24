<?php

namespace App\Logging;

use App\Support\SecretRedactor;
use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\WrappingFormatterInterface;
use Monolog\LogRecord;
use Throwable;

/**
 * Masks credentials in the output of another formatter, so that messages, context values,
 * exceptions and stack traces are all covered whatever the call site logged.
 *
 * Monolog's own RedactingFormatter is not used: it drops the record when a pattern fails and
 * replaces whole matches, which would hide the host of a webhook URL.
 */
final class SecretRedactingFormatter implements WrappingFormatterInterface
{
    public function __construct(private readonly FormatterInterface $formatter) {}

    public function getWrappedFormatter(): FormatterInterface
    {
        return $this->formatter;
    }

    public function format(LogRecord $record): mixed
    {
        return self::mask($this->formatter->format($record));
    }

    public function formatBatch(array $records): mixed
    {
        return self::mask($this->formatter->formatBatch($records));
    }

    /**
     * A line that cannot be masked is still written: losing it would hide the incident it reports.
     */
    public static function mask(mixed $formatted): mixed
    {
        try {
            return match (true) {
                is_string($formatted) => SecretRedactor::redact($formatted),
                is_array($formatted) => SecretRedactor::redactArray($formatted),
                default => $formatted,
            };
        } catch (Throwable) {
            return $formatted;
        }
    }
}
