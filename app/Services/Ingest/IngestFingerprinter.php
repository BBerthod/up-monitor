<?php

namespace App\Services\Ingest;

use App\Models\IngestSource;

/**
 * Computes the grouping key of an ingested event.
 *
 * Two events of the same source share a fingerprint when they have the same type, level,
 * exception class and normalized message. Volatile parts (SQL, values, ids, line numbers,
 * stack traces, repeated view wrappers) are stripped so recurring errors collapse together.
 */
class IngestFingerprinter
{
    public const MAX_TITLE_LENGTH = 500;

    /**
     * Human-readable form of a message, used as the issue title: no SQL segment, first line only,
     * no stack trace, a single "(View: …)". Values are kept (no placeholders).
     */
    public function summarize(string $message): string
    {
        return mb_substr($this->clean($message), 0, self::MAX_TITLE_LENGTH);
    }

    /**
     * Summary with volatile values replaced by placeholders: the input of the fingerprint.
     */
    public function normalize(string $message): string
    {
        $text = $this->clean($message);

        $text = preg_replace([
            '/\'[^\']*\'|"[^"]*"|`[^`]*`/',
            '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i',
            '/\b(?=[0-9a-f]*\d)[0-9a-f]{8,}\b/i',
            '/\b(?=[A-Za-z0-9]*\d)[A-Za-z0-9]{20,}\b/',
        ], ['<str>', '<uuid>', '<hex>', '<token>'], $text) ?? $text;

        // Numbers, except the driver error code of "SQLSTATE[HY000] [2002]" which tells causes apart.
        $text = preg_replace('/(?<![\w.])(?<!SQLSTATE\[\w{5}\] \[)\d+(?:\.\d+)?(?!\w)/', '<num>', $text) ?? $text;

        return mb_substr(trim($text), 0, self::MAX_TITLE_LENGTH);
    }

    private function clean(string $message): string
    {
        $raw = trim($message);

        // Laravel appends " (Connection: x, SQL: …)" to query exceptions; the SQL varies per call.
        $text = preg_replace('/\s*\(Connection:.*?(?=\s\(View:|\z)/s', '', $raw) ?? $raw;

        // First line only, and nothing after a "Stack trace" marker.
        $text = preg_split('/\R/', trim($text), 2)[0] ?? '';
        $text = preg_replace('/\s*Stack trace\b.*$/is', '', $text) ?? $text;

        // "(View: a) (View: b) (View: c)" nesting depth varies: keep the first one only.
        $text = preg_replace('/(\s*\(View: [^)]*\))(?:\s*\(View: [^)]*\))+/', '$1', $text) ?? $text;

        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return $text === '' ? $raw : $text;
    }

    /**
     * @param  array<string, mixed>|null  $context
     */
    public function fingerprint(IngestSource|int $sourceId, string $type, string $level, string $message, ?array $context = null): string
    {
        $id = $sourceId instanceof IngestSource ? $sourceId->id : $sourceId;

        $exceptionClass = data_get($context, 'exception.class');
        $exceptionClass = is_string($exceptionClass) ? $exceptionClass : '';

        return hash('sha256', implode("\n", [
            $id,
            $type,
            $level,
            $exceptionClass,
            $this->normalize($message),
        ]));
    }
}
