<?php

namespace App\Rules;

use App\Exceptions\UnsafeUrlException;
use App\Support\UrlSafetyValidator;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rejects a URL that targets a private, loopback, link-local or otherwise
 * reserved address (see UrlSafetyValidator). A hostname with no DNS answer at
 * all passes: a monitor must be creatable while its DNS is down, and every
 * request is validated again at send time by SafeHttp.
 */
class SafeUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        try {
            UrlSafetyValidator::assertSafe($value);
        } catch (UnsafeUrlException $e) {
            if (! $e->unresolved) {
                $fail('The :attribute must not point to a private or reserved address.');
            }
        }
    }
}
