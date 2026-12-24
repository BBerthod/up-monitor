<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A team's OAuth 2.0 grant on an AdSense account.
 *
 * The AdSense Management API v2 does not accept service accounts, so the
 * collector reads reports with an access token minted from this refresh token.
 * The refresh token is encrypted at rest and never leaves the server.
 */
class AdSenseOAuthConnection extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_ERROR = 'error';

    protected $table = 'adsense_oauth_connections';

    protected $fillable = [
        'team_id',
        'connected_by',
        'google_email',
        'refresh_token',
        'scopes',
        'status',
        'last_error',
        'last_error_at',
        'last_refreshed_at',
        'connected_at',
    ];

    protected $hidden = ['refresh_token'];

    protected function casts(): array
    {
        return [
            'refresh_token' => 'encrypted',
            'last_error_at' => 'datetime',
            'last_refreshed_at' => 'datetime',
            'connected_at' => 'datetime',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}
