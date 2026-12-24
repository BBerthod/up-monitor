<?php

namespace App\Support;

/**
 * Shortens a UTF-8 text to what a notification channel accepts. The ellipsis
 * counts towards the limit, and a character is never cut in half.
 */
final class TextLimit
{
    private const ELLIPSIS = '…';

    /**
     * Limit in characters. Counted in UTF-16 units, the strictest way a channel
     * counts them: an emoji is worth two.
     */
    public static function characters(string $text, int $max): string
    {
        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');

        if (strlen($utf16) <= $max * 2) {
            return $text;
        }

        return mb_convert_encoding(mb_strcut($utf16, 0, ($max - 1) * 2, 'UTF-16LE'), 'UTF-8', 'UTF-16LE').self::ELLIPSIS;
    }

    /** Limit in UTF-8 bytes. */
    public static function bytes(string $text, int $max): string
    {
        if (strlen($text) <= $max) {
            return $text;
        }

        return mb_strcut($text, 0, $max - strlen(self::ELLIPSIS), 'UTF-8').self::ELLIPSIS;
    }
}
