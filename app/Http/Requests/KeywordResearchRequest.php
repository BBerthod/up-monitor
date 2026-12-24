<?php

namespace App\Http\Requests;

use App\Services\Keywords\ResearchQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** May pay for one DataForSEO Labs call: seo:write, like the other SEO calls that pay. */
class KeywordResearchRequest extends FormRequest
{
    public const INTENTS = ['informational', 'navigational', 'commercial', 'transactional'];

    public const MAX_CONTAINS_SEEDS = 5;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->team_id !== null && $user->tokenCan('seo:write');
    }

    public function rules(): array
    {
        return [
            // "contains" makes one paid call per seed, one after the other in the request: at most
            // MAX_CONTAINS_SEEDS keeps the run short and its cost bounded.
            'seed_keywords' => ['required_without:target_domain', 'prohibits:target_domain', 'array', 'min:1',
                $this->input('match') === ResearchQuery::MATCH_CONTAINS ? 'max:'.self::MAX_CONTAINS_SEEDS : 'max:20'],
            // keyword_suggestions takes a keyword of at least three characters.
            'seed_keywords.*' => ['required', 'string', 'max:255', 'regex:/\S/u',
                Rule::when($this->input('match') === ResearchQuery::MATCH_CONTAINS, ['min:3'])],
            'match' => ['sometimes', 'string', Rule::in(ResearchQuery::MATCHES), 'prohibits:target_domain'],
            // A domain or subdomain, optionally given as a URL: reduced to its host.
            'target_domain' => ['required_without:seed_keywords', 'string', 'max:255',
                'regex:/^(https?:\/\/)?([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}(:\d+)?(\/\S*)?$/i'],
            'market' => ['required', 'string', Rule::in(array_keys((array) config('monitoring.keyword_serp.markets', [])))],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'min_volume' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'max_difficulty' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'intent' => ['sometimes', 'nullable', 'string', Rule::in(self::INTENTS)],
            // Keep keywords containing one of these words. At most 5, so that with the three other
            // filters the request stays within DataForSEO's 8 conditions; % and _ are wildcards there.
            'include' => ['sometimes', 'nullable', 'array', 'max:5'],
            'include.*' => ['required', 'string', 'max:100', 'regex:/\S/u', 'not_regex:/[%_\\\\]/'],
            'site_id' => ['sometimes', 'nullable', 'integer',
                Rule::exists('sites', 'id')->where('team_id', $this->user()?->team_id)],
            'dry_run' => ['sometimes', 'boolean'],
        ];
    }

    public function researchQuery(): ResearchQuery
    {
        $filters = [];
        foreach (['min_volume', 'max_difficulty'] as $key) {
            if ($this->filled($key)) {
                $filters[$key] = $this->integer($key);
            }
        }
        if ($this->filled('intent')) {
            $filters['intent'] = $this->string('intent')->toString();
        }
        if ($this->filled('include')) {
            $filters['include'] = array_map('strval', (array) $this->input('include'));
        }
        $market = $this->string('market')->toString();
        $limit = $this->integer('limit', 100);

        return $this->filled('seed_keywords')
            ? ResearchQuery::fromSeeds(array_map('strval', (array) $this->input('seed_keywords')), $market, $limit, $filters,
                $this->string('match', ResearchQuery::MATCH_PHRASE)->toString())
            : ResearchQuery::fromDomain($this->string('target_domain')->toString(), $market, $limit, $filters);
    }

    public function siteId(): ?int
    {
        return $this->filled('site_id') ? $this->integer('site_id') : null;
    }
}
