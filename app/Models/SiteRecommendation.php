<?php

namespace App\Models;

use App\Enums\RecommendationKind;
use App\Enums\RecommendationLevel;
use App\Enums\RecommendationStatus;
use App\Models\Traits\ScopedByTeam;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One recommendation of the weekly analysis of a site. team_id is never set by the
 * global scope: callers set it.
 */
class SiteRecommendation extends Model
{
    use HasFactory;
    use ScopedByTeam;

    protected $fillable = [
        'team_id',
        'site_id',
        'kind',
        'facet',
        'title',
        'title_key',
        'detail',
        'evidence',
        'impact',
        'effort',
        'status',
        'status_changed_at',
        'first_seen_on',
        'last_seen_on',
        'source_run_id',
        'vikunja_task_id',
        'tascinx_item_id',
    ];

    /** Mirror the column default so a freshly built model reads it before it is reloaded. */
    protected $attributes = [
        'status' => 'open',
    ];

    protected $casts = [
        'team_id' => 'integer',
        'site_id' => 'integer',
        'kind' => RecommendationKind::class,
        'impact' => RecommendationLevel::class,
        'effort' => RecommendationLevel::class,
        'status' => RecommendationStatus::class,
        'status_changed_at' => 'datetime',
        'first_seen_on' => 'date',
        'last_seen_on' => 'date',
        'vikunja_task_id' => 'integer',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('site_recommendations.status', [RecommendationStatus::OPEN->value, RecommendationStatus::MEASURING->value]);
    }

    /** Explicit team filter, for callers running without an authenticated user. */
    public function scopeForTeam(Builder $query, Team|int $team): Builder
    {
        return $query->where('site_recommendations.team_id', $team instanceof Team ? $team->id : $team);
    }

    /**
     * Most useful first: high impact before low, then cheap effort before costly
     * (a missing value ranks last in both), then the most recently seen, then id.
     */
    public function scopeRanked(Builder $query): Builder
    {
        return $query
            ->orderByRaw("CASE site_recommendations.impact WHEN 'high' THEN 0 WHEN 'medium' THEN 1 WHEN 'low' THEN 2 ELSE 3 END")
            ->orderByRaw("CASE site_recommendations.effort WHEN 'low' THEN 0 WHEN 'medium' THEN 1 WHEN 'high' THEN 2 ELSE 3 END")
            ->orderByDesc('site_recommendations.last_seen_on')
            ->orderBy('site_recommendations.id');
    }
}
