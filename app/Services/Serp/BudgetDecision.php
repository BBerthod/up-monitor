<?php

namespace App\Services\Serp;

readonly class BudgetDecision
{
    /**
     * @param  array<string, int>  $intervals
     * @param  list<string>  $allowedTiers
     * @param  array<string, float>  $unitCostsUsd  estimated cost of one check, per allowed tier
     */
    public function __construct(
        public array $intervals,
        public array $allowedTiers,
        public float $spentUsd,
        public float $projectedUsd,
        public bool $blocked,
        public float $budgetUsd,
        public array $unitCostsUsd,
    ) {}
}
