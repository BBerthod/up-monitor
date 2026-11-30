<?php

namespace App\Services\Keywords;

use App\Models\TrackedKeyword;

class SeedQueryFilter
{
    /** Returns the code of the first rule rejecting the query, or null when it is worth tracking. */
    public function reason(string $query): ?string
    {
        return match (true) {
            $this->hasSearchOperator($query) => 'E1',
            $this->looksLikeBotQuery($query) => 'E2',
            $this->mentionsThirdParty($query) => 'E3',
            $this->hasProductReference($query) => 'E4',
            default => null,
        };
    }

    private function hasSearchOperator(string $query): bool
    {
        return preg_match('/["“”„«»]|\b(?:site|filetype|inurl|intitle):| OR |(?:^|\s)-\p{L}/u', $query) === 1;
    }

    private function looksLikeBotQuery(string $query): bool
    {
        return mb_strlen($query) > 80 || count(preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: []) > 10;
    }

    private function mentionsThirdParty(string $query): bool
    {
        if (preg_match('/\b[a-z0-9-]+\.(?:com|fr|de|net|org|io|co|ch|be|es|it|nl)\b/iu', $query) === 1) {
            return true;
        }

        $haystack = ' '.TrackedKeyword::matchKey($query).' ';

        foreach ((array) config('monitoring.keyword_serp.seed_blocked_terms', []) as $term) {
            $needle = TrackedKeyword::matchKey((string) $term);

            if ($needle !== '' && str_contains($haystack, ' '.$needle.' ')) {
                return true;
            }
        }

        return false;
    }

    private function hasProductReference(string $query): bool
    {
        foreach (preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (mb_strlen($token) >= 5 && preg_match('/\p{L}/u', $token) === 1 && preg_match('/\d/', $token) === 1) {
                return true;
            }
        }

        return false;
    }
}
