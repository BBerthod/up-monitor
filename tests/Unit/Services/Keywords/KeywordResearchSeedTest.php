<?php

namespace Tests\Unit\Services\Keywords;

use App\Services\Keywords\KeywordResearchService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class KeywordResearchSeedTest extends TestCase
{
    private const SEEDS = ['calendrier des semis', 'espacement des plants', 'volume de terreau'];

    /** @return array<string, array{string, ?string}> */
    public static function keywords(): array
    {
        return [
            'seed contained' => ['calendrier des semis 2027', 'calendrier des semis'],
            'shared significant word' => ['calendrier 2027', 'calendrier des semis'],
            'shared word, other order' => ['terreau volume sac', 'volume de terreau'],
            'only a short function word in common' => ['lundi de pâques 2026', null],
            'only a long function word in common' => ['jours fériés des écoles', null],
            'nothing in common' => ['jours fériés 2026', null],
            'word inside another word does not count' => ['planteuse', null],
            'punctuation splits words' => ['semis-direct', 'calendrier des semis'],
        ];
    }

    #[DataProvider('keywords')]
    public function test_a_seed_is_attributed_only_on_a_significant_shared_word(string $keyword, ?string $expected): void
    {
        $this->assertSame($expected, KeywordResearchService::seedFor($keyword, self::SEEDS));
    }
}
