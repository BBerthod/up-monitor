<?php

namespace App\Enums;

enum IngestIssueStatus: string
{
    case OPEN = 'open';
    case RESOLVED = 'resolved';
    case IGNORED = 'ignored';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
