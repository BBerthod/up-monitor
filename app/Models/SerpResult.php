<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SerpResult extends Model
{
    /** @use HasFactory<\Database\Factories\SerpResultFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'serp_snapshot_id',
        'rank_absolute',
        'rank_group',
        'type',
        'domain',
        'url',
        'title',
        'is_ours',
    ];

    protected $casts = [
        'rank_absolute' => 'integer',
        'rank_group' => 'integer',
        'is_ours' => 'boolean',
    ];

    /** @return BelongsTo<SerpSnapshot, $this> */
    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(SerpSnapshot::class, 'serp_snapshot_id');
    }
}
