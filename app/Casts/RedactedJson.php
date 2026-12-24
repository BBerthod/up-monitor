<?php

namespace App\Casts;

use App\Support\SecretRedactor;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Same as the "array" cast, but every string is redacted on write
 * (see SecretRedactor): whatever sets the attribute, a secret never reaches the database.
 *
 * @implements CastsAttributes<array<mixed>|null, array<mixed>|null>
 */
class RedactedJson implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return $value === null ? null : json_decode($value, true);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return json_encode(SecretRedactor::redactArray((array) $value));
    }
}
