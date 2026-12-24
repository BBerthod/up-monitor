<?php

namespace App\Http\Requests;

use App\Models\Site;
use App\Models\TrackedKeyword;
use Illuminate\Foundation\Http\FormRequest;

class ReadKeywordSeoRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null || ! $user->tokenCan('seo:read')) {
            return false;
        }

        $keyword = $this->route('trackedKeyword');
        $site = $keyword instanceof TrackedKeyword ? $keyword->site : $this->route('site');

        return $site instanceof Site && $user->can('view', $site);
    }

    public function rules(): array
    {
        return [];
    }
}
