<?php

namespace App\Services\Keywords;

use App\Models\KeywordResearch;
use App\Models\TrackedKeyword;

/** A normalized keyword research request: what identifies it in the cache and what is sent. */
final readonly class ResearchQuery
{
    /** keyword_ideas, broad-match algorithm: ideas of the seeds' categories. */
    public const MATCH_BROAD = 'broad';

    /** keyword_ideas with closely_variants: the phrase-match algorithm. */
    public const MATCH_PHRASE = 'phrase';

    /** keyword_suggestions, one task per seed: keywords that contain the seed's words. */
    public const MATCH_CONTAINS = 'contains';

    public const MATCHES = [self::MATCH_BROAD, self::MATCH_PHRASE, self::MATCH_CONTAINS];

    /**
     * @param  list<string>  $seeds  Normalized, deduplicated and sorted; empty in domain mode.
     * @param  ?string  $match  One of MATCHES in seed mode, null in domain mode.
     * @param  array{min_volume?: int, max_difficulty?: int, intent?: string, include?: list<string>}  $filters
     */
    public function __construct(
        public string $mode,
        public array $seeds,
        public ?string $domain,
        public string $market,
        public int $limit,
        public array $filters,
        public ?string $match = null,
    ) {}

    /** @param  list<string>  $seeds */
    public static function fromSeeds(array $seeds, string $market, int $limit, array $filters, string $match = self::MATCH_PHRASE): self
    {
        $seeds = array_values(array_unique(array_filter(array_map(
            fn (string $seed): string => mb_substr(TrackedKeyword::normalize($seed), 0, 255), $seeds), fn (string $seed): bool => $seed !== '')));
        sort($seeds);

        return new self(KeywordResearch::MODE_SEEDS, $seeds, null, $market, $limit, self::normalizeFilters($filters), $match);
    }

    public static function fromDomain(string $domain, string $market, int $limit, array $filters): self
    {
        return new self(KeywordResearch::MODE_DOMAIN, [], self::normalizeDomain($domain), $market, $limit, self::normalizeFilters($filters));
    }

    /** Provider tasks the research sends: one per seed with "contains", else one. */
    public function taskCount(): int
    {
        return $this->match === self::MATCH_CONTAINS ? max(1, count($this->seeds)) : 1;
    }

    /** Keywords asked of each task: the limit shared between the seeds with "contains". */
    public function limitPerTask(): int
    {
        return (int) ceil($this->limit / $this->taskCount());
    }

    /** Include words normalized like keywords, deduplicated and sorted; dropped when none is left. */
    private static function normalizeFilters(array $filters): array
    {
        if (array_key_exists('include', $filters)) {
            $words = array_values(array_unique(array_filter(array_map(
                fn (string $word): string => TrackedKeyword::normalize($word), (array) $filters['include']), fn (string $word): bool => $word !== '')));
            sort($words);
            if ($words === []) {
                unset($filters['include']);
            } else {
                $filters['include'] = $words;
            }
        }

        return $filters;
    }

    /** Host only, lowercase, without scheme, "www.", path or port: the form keywords_for_site expects. */
    public static function normalizeDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $host = parse_url(str_contains($domain, '://') ? $domain : 'https://'.$domain, PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? $host : $domain;

        return rtrim(preg_replace('/^www\./', '', $host) ?? $host, '.');
    }
}
