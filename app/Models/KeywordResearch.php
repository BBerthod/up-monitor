<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** On-demand keyword research of a team, written by POST /api/keywords/research. */
class KeywordResearch extends Model
{
    public const MODE_SEEDS = 'seeds';

    public const MODE_DOMAIN = 'domain';

    public $timestamps = false;

    protected $table = 'keyword_researches';

    protected $fillable = [
        'team_id',
        'site_id',
        'mode',
        'seed_keywords',
        'target_domain',
        'market',
        'location_code',
        'language_code',
        'limit',
        'filters',
        'cache_key',
        'total_count',
        'items_count',
        'dataforseo_spend_id',
        'checked_at',
    ];

    protected $casts = [
        'seed_keywords' => 'array',
        'filters' => 'array',
        'location_code' => 'integer',
        'limit' => 'integer',
        'total_count' => 'integer',
        'items_count' => 'integer',
        'checked_at' => 'datetime',
    ];

    /** @return HasMany<KeywordResearchRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(KeywordResearchRow::class);
    }

    /** @return BelongsTo<DataForSeoSpend, $this> */
    public function spend(): BelongsTo
    {
        return $this->belongsTo(DataForSeoSpend::class, 'dataforseo_spend_id');
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
