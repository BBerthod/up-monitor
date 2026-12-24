<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSiteMilestoneRequest;
use App\Http\Requests\UpdateSiteMilestoneRequest;
use App\Models\Site;
use App\Models\SiteMilestone;
use App\Services\SiteMilestoneService;
use Illuminate\Http\RedirectResponse;

/** Session-authenticated twin of the API milestone endpoints, used by the site page. */
class SiteMilestoneController extends Controller
{
    public function store(StoreSiteMilestoneRequest $request, Site $site, SiteMilestoneService $milestones): RedirectResponse
    {
        $this->authorize('update', $site);

        $milestones->create($site, $request->validated());

        return back()->with('success', 'Milestone added.');
    }

    public function update(UpdateSiteMilestoneRequest $request, SiteMilestone $milestone): RedirectResponse
    {
        $this->authorize('update', $milestone);

        $milestone->update($request->validated());

        return back()->with('success', 'Milestone updated.');
    }

    public function destroy(SiteMilestone $milestone): RedirectResponse
    {
        $this->authorize('delete', $milestone);

        $milestone->delete();

        return back()->with('success', 'Milestone deleted.');
    }
}
