<?php

namespace App\Models;

use App\Enums\WarmRunStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WarmRun extends Model
{
    use HasFactory;

    protected $fillable = [
        'warm_site_id',
        'urls_total',
        'urls_hit',
        'urls_miss',
        'urls_error',
        'avg_response_ms',
        'verify_total',
        'verify_hit',
        'status',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'status' => WarmRunStatus::class,
        'urls_total' => 'integer',
        'urls_hit' => 'integer',
        'urls_miss' => 'integer',
        'urls_error' => 'integer',
        'avg_response_ms' => 'integer',
        'verify_total' => 'integer',
        'verify_hit' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function warmSite(): BelongsTo
    {
        return $this->belongsTo(WarmSite::class);
    }

    public function urls(): HasMany
    {
        return $this->hasMany(WarmRunUrl::class);
    }

    /**
     * True when the run carries a cache verification pass (verify_total / verify_hit,
     * set by RunWarmSite after the warming loop). NULL / 0 = no pass: older runs,
     * time budget exhausted, nothing warmed without error.
     */
    public function hasVerification(): bool
    {
        return $this->verify_total !== null && $this->verify_total > 0;
    }

    /**
     * Ratio of the first access of each URL being a cache hit (0.0 – 1.0). That access
     * is EXPIRED/MISS by construction on a freshly warmed CDN, so it understates what
     * visitors get. Returns null when no URLs have been processed yet.
     */
    public function getFirstAccessHitRatioAttribute(): ?float
    {
        if ($this->urls_total === 0) {
            return null;
        }

        return round($this->urls_hit / $this->urls_total, 4);
    }

    /**
     * Cache hit ratio (0.0 – 1.0) the product exposes: the one measured by the
     * verification pass (sample of warmed URLs re-requested) when the run has one,
     * the first-access ratio otherwise.
     */
    public function getHitRatioAttribute(): ?float
    {
        if ($this->hasVerification()) {
            return round($this->verify_hit / $this->verify_total, 4);
        }

        return $this->first_access_hit_ratio;
    }

    /**
     * True when the CDN does not cache the warmed pages: at least 90 % of the
     * run's measurable URLs (total minus errors) came back as 'bypass'
     * (explicit DYNAMIC/BYPASS signal).
     */
    public static function isCdnBypassed(int $bypass, int $total, int $errors = 0): bool
    {
        $measured = $total - $errors;

        return $measured > 0 && $bypass / $measured >= 0.9;
    }

    /**
     * Total duration of the run in seconds.
     * Returns null while the run is still in progress.
     */
    public function getDurationSecondsAttribute(): ?int
    {
        if ($this->completed_at === null) {
            return null;
        }

        return (int) $this->started_at->diffInSeconds($this->completed_at);
    }
}
