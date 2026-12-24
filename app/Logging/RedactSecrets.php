<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\SlackWebhookHandler;
use Monolog\LogRecord;
use Throwable;

/**
 * Logging tap (config/logging.php) masking credentials in everything a channel writes.
 *
 * Set it on each channel that writes, not on `stack`: a stack reuses the handlers of its
 * channels, already wrapped, and Laravel ignores taps on the `emergency` channel.
 */
final class RedactSecrets
{
    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getLogger()->getHandlers() as $handler) {
            if ($handler instanceof FormattableHandlerInterface) {
                $handler->setFormatter(new SecretRedactingFormatter($handler->getFormatter()));
            }

            // Slack attachments are built from the record itself, without calling the formatter.
            if ($handler instanceof SlackWebhookHandler) {
                $handler->pushProcessor(self::maskRecord(...));
            }
        }
    }

    private static function maskRecord(LogRecord $record): LogRecord
    {
        try {
            // Same normalization as the handler, done early so that exceptions become maskable text.
            $normalizer = new NormalizerFormatter;

            return $record->with(
                message: SecretRedactingFormatter::mask($record->message),
                context: SecretRedactingFormatter::mask($normalizer->normalizeValue($record->context)),
                extra: SecretRedactingFormatter::mask($normalizer->normalizeValue($record->extra)),
            );
        } catch (Throwable) {
            return $record;
        }
    }
}
