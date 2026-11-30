<?php

namespace App\Http\Requests;

use App\Enums\IngestIssueStatus;
use App\Models\IngestSource;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateIngestIssueRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Team isolation goes through the source (the issue has no team scope of its own).
        $source = IngestSource::withoutGlobalScopes()->find($this->route('issue')?->source_id);

        return $source !== null && $this->user()->can('update', $source);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(IngestIssueStatus::class)],
        ];
    }
}
