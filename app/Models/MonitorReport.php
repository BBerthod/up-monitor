<?php

namespace App\Models;

use App\Models\Traits\BelongsToTeam;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One run of the external /monitor skill, pushed to POST /api/monitor-reports.
 *
 * payload = {todo: [...], sites: [...]}; site_aliases is the distinct list of
 * sites[].alias, kept as its own column so a site's history can be found with
 * a jsonb containment query without opening every payload.
 */
class MonitorReport extends Model
{
    use BelongsToTeam, HasFactory;

    protected $fillable = [
        'team_id',
        'run_id',
        'run_at',
        'scope',
        'organization',
        'verdict',
        'counts',
        'artifact_url',
        'site_aliases',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'run_at' => 'datetime',
            'counts' => 'array',
            'site_aliases' => 'array',
            'payload' => 'array',
        ];
    }
}
