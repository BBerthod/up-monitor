<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContainerMetric extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'server_container_id',
        'cpu_percent',
        'mem_used_mb',
        'mem_limit_mb',
        'captured_at',
    ];

    protected function casts(): array
    {
        return [
            'server_container_id' => 'integer',
            'cpu_percent' => 'decimal:2',
            'mem_used_mb' => 'integer',
            'mem_limit_mb' => 'integer',
            'captured_at' => 'datetime',
        ];
    }

    public function serverContainer(): BelongsTo
    {
        return $this->belongsTo(ServerContainer::class);
    }
}
