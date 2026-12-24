<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LabsRankedKeyword extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'labs_snapshot_id',
        'keyword',
        'search_volume',
        'keyword_difficulty',
        'cpc',
        'serp_type',
        'position',
        'rank_absolute',
        'url',
        'etv',
    ];

    protected $casts = [
        'search_volume' => 'integer',
        'keyword_difficulty' => 'integer',
        'cpc' => 'decimal:4',
        'position' => 'integer',
        'rank_absolute' => 'integer',
        'etv' => 'float',
    ];
}
