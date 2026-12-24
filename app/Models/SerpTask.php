<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class SerpTask extends Model
{
    /** @use HasFactory<\Database\Factories\SerpTaskFactory> */
    use HasFactory;

    public const STATUS_POSTED = 'posted';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public $timestamps = false;

    protected static function booted(): void
    {
        // The ledger keeps its owner once the keyword or the site is deleted.
        static::creating(function (SerpTask $task): void {
            if ($task->tracked_keyword_id === null || ($task->site_id !== null && $task->team_id !== null)) {
                return;
            }
            $owner = DB::table('tracked_keywords')->join('sites', 'sites.id', '=', 'tracked_keywords.site_id')
                ->where('tracked_keywords.id', $task->tracked_keyword_id)
                ->first(['tracked_keywords.site_id', 'sites.team_id']);
            $task->site_id ??= $owner?->site_id;
            $task->team_id ??= $owner?->team_id;
        });
    }

    protected $fillable = [
        'tracked_keyword_id',
        'site_id',
        'team_id',
        'provider',
        'provider_task_id',
        'depth',
        'cost_usd',
        'status',
        'posted_at',
        'completed_at',
        'error',
    ];

    protected $casts = [
        'depth' => 'integer',
        'cost_usd' => 'decimal:6',
        'posted_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /**
     * Null once the keyword is deleted.
     *
     * @return BelongsTo<TrackedKeyword, $this>
     */
    public function trackedKeyword(): BelongsTo
    {
        return $this->belongsTo(TrackedKeyword::class);
    }

    /**
     * Null once the site is deleted.
     *
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Use an exclusive upper bound so adjacent budget windows never overlap.
     *
     * @param  Builder<SerpTask>  $q
     * @return Builder<SerpTask>
     */
    public function scopeSpentBetween(Builder $q, CarbonInterface $from, CarbonInterface $to): Builder
    {
        return $q->where('posted_at', '>=', $from->toImmutable()->utc())
            ->where('posted_at', '<', $to->toImmutable()->utc());
    }

    /** Spending of one team, or of the whole instance when no team is given. */
    public static function spentThisMonth(?int $teamId = null): float
    {
        $from = CarbonImmutable::now('UTC')->startOfMonth();

        return (float) static::query()->spentBetween($from, $from->addMonth())
            ->when($teamId !== null, fn (Builder $q) => $q->where('team_id', $teamId))->sum('cost_usd');
    }
}
