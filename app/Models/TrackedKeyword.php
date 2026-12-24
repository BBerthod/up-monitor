<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class TrackedKeyword extends Model
{
    /** @use HasFactory<\Database\Factories\TrackedKeywordFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'location_code' => 'integer',
        'is_target' => 'boolean',
        'monthly_revenue' => 'decimal:2',
        'tier_changed_at' => 'datetime',
        'next_check_at' => 'datetime',
        'last_checked_at' => 'datetime',
        'last_position' => 'integer',
        'last_seen_top20_at' => 'datetime',
        'gsc_impressions_28d' => 'integer',
        'search_volume' => 'integer',
        'keyword_difficulty' => 'integer',
        'metrics_checked_at' => 'datetime',
        'active' => 'boolean',
        'tier_locked' => 'boolean',
    ];

    public static function normalize(string $keyword): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($keyword, 'UTF-8')) ?? '');
    }

    /** Identity used to detect duplicates: case, accents, typographic quotes, dashes and blanks are folded. */
    public static function matchKey(string $keyword): string
    {
        $folded = strtr(self::normalize($keyword), [
            '’' => "'", '‘' => "'", '‚' => "'", '‛' => "'", '´' => "'", '`' => "'",
            '«' => '"', '»' => '"', '“' => '"', '”' => '"', '„' => '"',
        ]);
        $folded = preg_replace('/[\-_\x{2010}-\x{2015}\x{2212}]+/u', ' ', $folded) ?? $folded;

        // Blanks around a double quote are dropped so « énigme » and "énigme" meet.
        $folded = preg_replace('/\s*"\s*/u', '"', $folded) ?? $folded;

        return trim(preg_replace('/\s+/u', ' ', Str::ascii($folded)) ?? '');
    }

    /**
     * Whether a match key contains one of the given match keys as whole words.
     *
     * @param  list<string>  $needles
     */
    public static function containsWholeKey(string $key, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($needle, '/').'(?![\p{L}\p{N}])/u', $key) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keywords of active sites, optionally of one team: the paid-check perimeter.
     *
     * @param  Builder<TrackedKeyword>  $query
     * @return Builder<TrackedKeyword>
     */
    public function scopeOnActiveSites(Builder $query, ?int $teamId = null): Builder
    {
        return $query->whereIn($query->qualifyColumn('site_id'), Site::withoutGlobalScopes()->where('is_active', true)
            ->when($teamId !== null, fn (Builder $sites) => $sites->where('team_id', $teamId))->select('id'));
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return HasMany<TrackedKeywordDaily, $this> */
    public function daily(): HasMany
    {
        return $this->hasMany(TrackedKeywordDaily::class);
    }

    /** @return HasMany<SerpTask, $this> */
    public function serpTasks(): HasMany
    {
        return $this->hasMany(SerpTask::class);
    }

    /** @return HasMany<SerpSnapshot, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(SerpSnapshot::class);
    }

    /** @return HasOne<SerpSnapshot, $this> */
    public function latestSnapshot(): HasOne
    {
        return $this->hasOne(SerpSnapshot::class)->latestOfMany('checked_at');
    }
}
