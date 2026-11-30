<?php

namespace App\Models;

use App\Casts\RedactedJson;
use App\Enums\SmokeTestStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeployEvent extends Model
{
    use HasFactory;

    protected $fillable = [
        'team_id',
        'application_id',
        'application_name',
        'commit_sha',
        'deployed_at',
        'smoke_test_status',
        'smoke_test_results',
        'rollback_triggered',
    ];

    protected $casts = [
        'team_id' => 'integer',
        'deployed_at' => 'datetime',
        'smoke_test_status' => SmokeTestStatus::class,
        'smoke_test_results' => RedactedJson::class,
        'rollback_triggered' => 'boolean',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Events of one team. A null team matches nothing: unattributed events
     * (team_id NULL) are never shown.
     */
    public function scopeForTeam(Builder $query, ?int $teamId): Builder
    {
        return $teamId === null
            ? $query->whereRaw('1 = 0')
            : $query->where($query->qualifyColumn('team_id'), $teamId);
    }

    public function isPending(): bool
    {
        return $this->smoke_test_status === SmokeTestStatus::PENDING;
    }

    public function hasFailed(): bool
    {
        return $this->smoke_test_status === SmokeTestStatus::FAILED;
    }

    public function hasPassed(): bool
    {
        return $this->smoke_test_status === SmokeTestStatus::PASSED;
    }
}
