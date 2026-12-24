<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LabsCompetitor extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'labs_snapshot_id',
        'domain',
        'avg_position',
        'intersections',
        'organic_etv',
        'organic_count',
    ];

    protected $casts = [
        'avg_position' => 'float',
        'intersections' => 'integer',
        'organic_etv' => 'float',
        'organic_count' => 'integer',
    ];
}
