<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Second factor of one account. Kept out of the users table so that no query or
 * serialization of a user ever carries it.
 */
class TwoFactorAuthentication extends Model
{
    protected $fillable = ['secret', 'recovery_codes', 'last_used_step', 'confirmed_at'];

    protected $hidden = ['secret', 'recovery_codes', 'last_used_step'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'recovery_codes' => 'array',
            'last_used_step' => 'integer',
            'confirmed_at' => 'datetime',
        ];
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
