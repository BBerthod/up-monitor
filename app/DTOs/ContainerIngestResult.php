<?php

namespace App\DTOs;

use Illuminate\Support\Collection;

readonly class ContainerIngestResult
{
    public function __construct(
        public int $services,
        public int $events,
        public Collection $containers,
    ) {}
}
