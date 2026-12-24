<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One keyword of an on-demand research; any metric DataForSEO did not return is null. */
class KeywordResearchRow extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'keyword_research_id',
        'keyword',
        'seed',
        'search_volume',
        'keyword_difficulty',
        'cpc',
        'competition',
        'intent',
        'monthly_searches',
        'position',
    ];

    protected $casts = [
        'search_volume' => 'integer',
        'keyword_difficulty' => 'integer',
        'cpc' => 'float',
        'competition' => 'float',
        'monthly_searches' => 'array',
        'position' => 'integer',
    ];

    /** @return BelongsTo<KeywordResearch, $this> */
    public function research(): BelongsTo
    {
        return $this->belongsTo(KeywordResearch::class, 'keyword_research_id');
    }
}
