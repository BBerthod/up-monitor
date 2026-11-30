<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmokeTestConfig extends Model
{
    use HasFactory;

    protected $fillable = [
        'team_id',
        'application_id',
        'application_name',
        'tests',
        'is_active',
    ];

    protected $casts = [
        'team_id' => 'integer',
        'tests' => 'array',
        'is_active' => 'boolean',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Configurations of one team. A null team matches nothing: unattributed
     * configurations (team_id NULL) are never shown.
     */
    public function scopeForTeam(Builder $query, ?int $teamId): Builder
    {
        return $teamId === null
            ? $query->whereRaw('1 = 0')
            : $query->where($query->qualifyColumn('team_id'), $teamId);
    }
}
