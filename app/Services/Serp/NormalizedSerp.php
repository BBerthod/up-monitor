<?php

namespace App\Services\Serp;

use Carbon\CarbonImmutable;

final readonly class NormalizedSerp
{
    /**
     * @param  list<array{rank_absolute: int, rank_group: int, type: string, domain: string, url: ?string, title: ?string, name?: ?string}>  $items
     * @param  list<array{domain: string, url: ?string}>  $aiOverviewReferences
     * @param  ?string  $keyword  Query the provider ran, to check a task adopted from its tag alone.
     */
    public function __construct(
        public CarbonImmutable $checkedAt,
        public array $items,
        public array $aiOverviewReferences,
        public ?string $keyword = null,
    ) {}
}
