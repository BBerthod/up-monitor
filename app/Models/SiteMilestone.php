<?php

namespace App\Models;

use App\Enums\MilestoneCategory;
use App\Enums\MilestoneConfidence;
use App\Enums\MilestoneMetric;
use App\Enums\MilestoneOrigin;
use App\Enums\MilestoneStatus;
use App\Enums\MilestoneVerdict;
use App\Models\Traits\ScopedByTeam;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One intervention on a site (or, with a null site_id, a marker shared by every
 * site of the team). team_id is never set by the global scope: callers set it.
 */
class SiteMilestone extends Model
{
    use HasFactory;
    use ScopedByTeam;

    protected $fillable = [
        'team_id',
        'site_id',
        'occurred_on',
        'ended_on',
        'category',
        'title',
        'detail',
        'expected_metric',
        'source',
        'confidence',
        'origin',
        'status',
        'deploy_event_id',
        'import_key',
    ];

    /** Mirror the column defaults so a freshly built model reads them before it is reloaded. */
    protected $attributes = [
        'origin' => 'manual',
        'status' => 'confirmed',
    ];

    protected $casts = [
        'team_id' => 'integer',
        'site_id' => 'integer',
        'occurred_on' => 'date',
        'ended_on' => 'date',
        'category' => MilestoneCategory::class,
        'expected_metric' => MilestoneMetric::class,
        'confidence' => MilestoneConfidence::class,
        'origin' => MilestoneOrigin::class,
        'status' => MilestoneStatus::class,
        'impact_before' => 'float',
        'impact_after' => 'float',
        'impact_delta_pct' => 'float',
        'impact_verdict' => MilestoneVerdict::class,
        'impact_computed_at' => 'datetime',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function deployEvent(): BelongsTo
    {
        return $this->belongsTo(DeployEvent::class);
    }

    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->where('status', MilestoneStatus::CONFIRMED->value);
    }

    /** Milestones of the site plus the markers shared by the whole team (site_id NULL). */
    public function scopeForSiteWithGlobal(Builder $query, Site $site): Builder
    {
        return $query
            ->where('team_id', $site->team_id)
            ->where(fn (Builder $q) => $q->where('site_id', $site->id)->orWhereNull('site_id'));
    }

    /**
     * Milestones overlapping [$from, $to]: a ranged milestone is kept while any
     * part of it falls in the window. Either bound may be null (open).
     */
    public function scopeBetween(Builder $query, CarbonInterface|string|null $from, CarbonInterface|string|null $to): Builder
    {
        return $query
            ->when($from !== null, fn (Builder $q) => $q->whereRaw('COALESCE(ended_on, occurred_on) >= ?', [$from]))
            ->when($to !== null, fn (Builder $q) => $q->where('occurred_on', '<=', $to));
    }
}
