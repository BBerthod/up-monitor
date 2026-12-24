<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SerpSnapshot extends Model
{
    /** @use HasFactory<\Database\Factories\SerpSnapshotFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'tracked_keyword_id',
        'serp_task_id',
        'checked_at',
        'depth',
        'position',
        'our_url',
        'target_matched',
        'features',
        'has_ai_overview',
        'ai_overview_cites_us',
        'local_pack_position',
        'knowledge_panel_ours',
        'provider_metadata',
        'serp_details',
    ];

    protected $casts = [
        'checked_at' => 'datetime',
        'depth' => 'integer',
        'position' => 'integer',
        'target_matched' => 'boolean',
        'features' => 'array',
        'has_ai_overview' => 'boolean',
        'ai_overview_cites_us' => 'boolean',
        'local_pack_position' => 'integer',
        'knowledge_panel_ours' => 'boolean',
        'provider_metadata' => 'array',
        'serp_details' => 'array',
    ];

    /** @return BelongsTo<TrackedKeyword, $this> */
    public function trackedKeyword(): BelongsTo
    {
        return $this->belongsTo(TrackedKeyword::class);
    }

    /** @return HasMany<SerpResult, $this> */
    public function results(): HasMany
    {
        return $this->hasMany(SerpResult::class);
    }

    /** @return BelongsTo<SerpTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(SerpTask::class, 'serp_task_id');
    }
}
