<?php

namespace App\DTOs;

use App\Models\IngestEvent;
use App\Models\IngestIssue;

final readonly class IngestRecordResult
{
    public function __construct(
        public IngestIssue $issue,
        public ?IngestEvent $event,
        public bool $ignored,
    ) {}
}
