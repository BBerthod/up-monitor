<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** On-demand top 10 of a query, written by the SERP overlap. */
class SerpQuery extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'team_id',
        'market',
        'keyword',
        'location_code',
        'language_code',
        'results',
        'dataforseo_spend_id',
        'checked_at',
    ];

    protected $casts = [
        'location_code' => 'integer',
        'results' => 'array',
        'checked_at' => 'datetime',
    ];

    /** @return BelongsTo<DataForSeoSpend, $this> */
    public function spend(): BelongsTo
    {
        return $this->belongsTo(DataForSeoSpend::class, 'dataforseo_spend_id');
    }
}
