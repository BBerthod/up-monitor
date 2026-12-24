<?php

namespace App\Models;

use App\Enums\HeartbeatPingStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One ping received by a heartbeat. Append-only: there is no updated_at.
 */
class HeartbeatPing extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'heartbeat_id',
        'status',
        'duration_seconds',
        'size_bytes',
        'exit_code',
        'message',
    ];

    protected $casts = [
        'status' => HeartbeatPingStatus::class,
        'duration_seconds' => 'integer',
        'size_bytes' => 'integer',
        'exit_code' => 'integer',
    ];

    public function heartbeat(): BelongsTo
    {
        return $this->belongsTo(Heartbeat::class);
    }
}
