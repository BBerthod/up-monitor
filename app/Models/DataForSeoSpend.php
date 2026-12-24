<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DataForSeoSpend extends Model
{
    public $timestamps = false;

    protected $table = 'dataforseo_spends';

    protected $fillable = [
        'team_id',
        'site_id',
        'endpoint',
        'provider_task_id',
        'tasks',
        'row_count',
        'cost_usd',
        'estimated',
        'spent_at',
    ];

    protected $casts = [
        'tasks' => 'integer',
        'row_count' => 'integer',
        'cost_usd' => 'decimal:6',
        'estimated' => 'boolean',
        'spent_at' => 'datetime',
    ];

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
     * Exclusive upper bound, like the SERP ledger.
     *
     * @param  Builder<DataForSeoSpend>  $q
     * @return Builder<DataForSeoSpend>
     */
    public function scopeInMonth(Builder $q, CarbonImmutable $month): Builder
    {
        $from = $month->utc()->startOfMonth();

        return $q->where('spent_at', '>=', $from)->where('spent_at', '<', $from->addMonth());
    }

    public static function spentThisMonth(int $teamId): float
    {
        return (float) static::query()->inMonth(CarbonImmutable::now('UTC'))->where('team_id', $teamId)->sum('cost_usd');
    }
}
