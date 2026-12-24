<?php

namespace App\Models;

use App\Enums\KpiRegressionSeverity;
use App\Enums\KpiSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BusinessKpiIncident extends Model
{
    use HasFactory;

    protected $fillable = [
        'site',
        'site_id',
        'team_id',
        'source',
        'metric',
        'severity',
        'baseline_value',
        'current_value',
        'delta_pct',
        'detected_at',
        'resolved_at',
        'notification_sent_at',
    ];

    protected $casts = [
        'site_id' => 'integer',
        'team_id' => 'integer',
        'source' => KpiSource::class,
        'severity' => KpiRegressionSeverity::class,
        'baseline_value' => 'decimal:4',
        'current_value' => 'decimal:4',
        'delta_pct' => 'decimal:4',
        'detected_at' => 'datetime',
        'resolved_at' => 'datetime',
        'notification_sent_at' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->whereNull('resolved_at');
    }

    public function scopeResolved($query)
    {
        return $query->whereNotNull('resolved_at');
    }

    /**
     * Incidents stored under the hostname key $site, for one owner.
     *
     * A hostname is free text that sites of different teams can share, so a read
     * made for a site passes its id: only that site's incidents under the key are
     * kept. A read without a site id (monitor without a site) only sees the
     * incidents written without a site for the same team: never those of a site
     * that shares the hostname, nor those of another team. Like
     * KpiSnapshot::scopeForSite(), with the team standing in for the missing site.
     */
    public function scopeForOwner(Builder $query, string $site, ?int $siteId, ?int $teamId): Builder
    {
        return $query->where('site', $site)
            ->when(
                $siteId !== null,
                fn (Builder $query) => $query->where('site_id', $siteId),
                fn (Builder $query) => $query->whereNull('site_id')->when(
                    $teamId !== null,
                    fn (Builder $query) => $query->where('team_id', $teamId),
                    fn (Builder $query) => $query->whereNull('team_id'),
                ),
            );
    }

    /**
     * Find an open (unresolved) incident for a (site, source, metric) triple of one owner.
     */
    public static function findOpen(string $site, KpiSource $source, string $metric, ?int $siteId, ?int $teamId): ?self
    {
        return static::forOwner($site, $siteId, $teamId)
            ->where('source', $source->value)
            ->where('metric', $metric)
            ->whereNull('resolved_at')
            ->latest('detected_at')
            ->first();
    }

    public function resolve(): void
    {
        $this->update(['resolved_at' => now()]);
    }

    public function markNotified(): void
    {
        $this->update(['notification_sent_at' => now()]);
    }

    /**
     * The `incident` object of the business_kpi.regression webhook.
     *
     * @return array<string, mixed>
     */
    public function toWebhookPayload(): array
    {
        return [
            'id' => $this->id,
            'site' => $this->site,
            'source' => $this->source->value,
            'metric' => $this->metric,
            'severity' => $this->severity->value,
            'baseline_value' => $this->baseline_value,
            'current_value' => $this->current_value,
            'delta_pct' => $this->delta_pct,
            'detected_at' => $this->detected_at->toIso8601String(),
        ];
    }
}
