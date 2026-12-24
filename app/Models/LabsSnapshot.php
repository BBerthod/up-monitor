<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LabsSnapshot extends Model
{
    public const KIND_RANKED_KEYWORDS = 'ranked_keywords';

    public const KIND_COMPETITORS = 'competitors';

    public const KINDS = [self::KIND_RANKED_KEYWORDS, self::KIND_COMPETITORS];

    public $timestamps = false;

    protected $fillable = [
        'site_id',
        'kind',
        'market',
        'location_code',
        'language_code',
        'target',
        'total_count',
        'items_count',
        'dataforseo_spend_id',
        'fetched_at',
    ];

    protected $casts = [
        'location_code' => 'integer',
        'total_count' => 'integer',
        'items_count' => 'integer',
        'fetched_at' => 'datetime',
    ];

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<DataForSeoSpend, $this> */
    public function spend(): BelongsTo
    {
        return $this->belongsTo(DataForSeoSpend::class, 'dataforseo_spend_id');
    }

    /** @return HasMany<LabsRankedKeyword, $this> */
    public function rankedKeywords(): HasMany
    {
        return $this->hasMany(LabsRankedKeyword::class);
    }

    /** @return HasMany<LabsCompetitor, $this> */
    public function competitors(): HasMany
    {
        return $this->hasMany(LabsCompetitor::class);
    }
}
