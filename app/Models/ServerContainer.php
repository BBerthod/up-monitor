<?php

namespace App\Models;

use App\Support\Containers\ContainerGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServerContainer extends Model
{
    use HasFactory;

    protected $fillable = [
        'server_id',
        'site_id',
        'site_link_manual',
        'key',
        'kind',
        'project',
        'name',
        'image',
        'image_size_mb',
        'state',
        'health',
        'replicas_running',
        'replicas_desired',
        'update_state',
        'service_updated_at',
        'container_id',
        'restart_count',
        'exit_code',
        'started_at',
        'cpu_percent',
        'mem_used_mb',
        'mem_limit_mb',
        'unhealthy_streak',
        'down_since',
        'partial_since',
        'mem_high_since',
        'cpu_high_since',
        'last_seen_at',
        'removed_at',
    ];

    protected function casts(): array
    {
        return [
            'server_id' => 'integer',
            'site_id' => 'integer',
            'site_link_manual' => 'boolean',
            'image_size_mb' => 'integer',
            'replicas_running' => 'integer',
            'replicas_desired' => 'integer',
            'service_updated_at' => 'datetime',
            'restart_count' => 'integer',
            'exit_code' => 'integer',
            'started_at' => 'datetime',
            'cpu_percent' => 'decimal:2',
            'mem_used_mb' => 'integer',
            'mem_limit_mb' => 'integer',
            'unhealthy_streak' => 'integer',
            'down_since' => 'datetime',
            'partial_since' => 'datetime',
            'mem_high_since' => 'datetime',
            'cpu_high_since' => 'datetime',
            'last_seen_at' => 'datetime',
            'removed_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withoutGlobalScopes();
    }

    public function metrics(): HasMany
    {
        return $this->hasMany(ContainerMetric::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ContainerEvent::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('removed_at');
    }

    public function scopeForTeam(Builder $q, int $teamId): Builder
    {
        return $q->whereHas('server', fn (Builder $s): Builder => $s->withoutGlobalScopes()->where('team_id', $teamId));
    }

    public function memRatio(): ?float
    {
        if ($this->mem_limit_mb === null || $this->mem_limit_mb === 0) {
            return null;
        }

        return round($this->mem_used_mb / $this->mem_limit_mb, 2);
    }

    public function group(): string
    {
        return ContainerGroup::for($this);
    }
}
