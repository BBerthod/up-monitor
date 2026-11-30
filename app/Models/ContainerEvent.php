<?php

namespace App\Models;

use App\Enums\ContainerEventType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContainerEvent extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'server_container_id',
        'type',
        'occurred_at',
        'exit_code',
        'message',
        'source_ref',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'server_container_id' => 'integer',
            'type' => ContainerEventType::class,
            'occurred_at' => 'datetime',
            'exit_code' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function serverContainer(): BelongsTo
    {
        return $this->belongsTo(ServerContainer::class);
    }
}
