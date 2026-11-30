<?php

namespace App\Exceptions;

use RuntimeException;

class UnsafeUrlException extends RuntimeException
{
    /**
     * @param  bool  $unresolved  The host simply has no DNS answer (as opposed to pointing somewhere forbidden).
     */
    public function __construct(string $url, string $reason = '', public readonly bool $unresolved = false)
    {
        $message = "URL is not safe: {$url}";
        if ($reason !== '') {
            $message .= " ({$reason})";
        }

        parent::__construct($message);
    }
}
