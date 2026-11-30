<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateSiteSeoBriefRequest;
use App\Models\Site;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SiteSeoBriefController extends Controller
{
    public function update(Request $request, Site $site): RedirectResponse
    {
        $this->authorize('update', $site);

        $data = $request->validate(UpdateSiteSeoBriefRequest::briefRules(), [], UpdateSiteSeoBriefRequest::briefAttributes());
        DB::transaction(function () use ($site, $request, $data): void {
            Site::query()->whereKey($site->id)->lockForUpdate()->firstOrFail();
            $site->seoBrief()->updateOrCreate([], [...$data, 'updated_by' => $request->user()->id]);
        });

        return back()->with('success', 'SEO brief saved.');
    }
}
