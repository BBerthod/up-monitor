<?php

namespace App\Http\Controllers;

use App\Enums\RecommendationStatus;
use App\Exceptions\TascinxException;
use App\Exceptions\VikunjaException;
use App\Http\Requests\SendToAgentRequest;
use App\Http\Requests\UpdateSiteRecommendationStatusRequest;
use App\Models\SiteRecommendation;
use App\Services\SiteRecommendationService;
use App\Services\Tascinx\TascinxAgentDispatcher;
use App\Services\Tascinx\TascinxTaskService;
use App\Services\Vikunja\VikunjaTaskService;
use Illuminate\Http\RedirectResponse;

/** Session-authenticated twin of the API recommendation endpoints, used by the week and site pages. */
class SiteRecommendationController extends Controller
{
    public function update(UpdateSiteRecommendationStatusRequest $request, SiteRecommendation $recommendation, SiteRecommendationService $recommendations): RedirectResponse
    {
        $this->authorize('update', $recommendation);

        $recommendations->setStatus($recommendation, RecommendationStatus::from($request->validated('status')));

        return back()->with('success', 'Recommendation updated.');
    }

    /**
     * Hand the recommendation to a Claude or Codex agent through the @claude
     * board. Idempotent per agent; the board being down is a flash message.
     */
    public function toAgent(SendToAgentRequest $request, SiteRecommendation $recommendation, TascinxAgentDispatcher $dispatcher): RedirectResponse
    {
        $this->authorize('update', $recommendation);

        abort_unless($dispatcher->isEnabledFor($recommendation->team_id), 403);

        $agent = (string) $request->validated('agent');
        $name = $agent === 'codex' ? 'Codex' : 'Claude';

        try {
            $sent = $dispatcher->send($recommendation, $agent);
        } catch (TascinxException $e) {
            report($e);

            return back()->with('error', "Tascinx n'a pas répondu, la carte n'a pas été envoyée à {$name}.");
        }

        return back()->with('success', $sent['created'] ? "Carte envoyée à {$name}" : "Carte déjà envoyée à {$name}");
    }

    /**
     * Put the recommendation on the team's board: Tascinx when it is enabled for
     * the team, Vikunja otherwise (SiteRecommendationService::cardProvider).
     * Idempotent: a recommendation that already has a card, in either board, is
     * left alone. A board being off or down is a flash message, never an exception.
     */
    public function kanban(
        SiteRecommendation $recommendation,
        SiteRecommendationService $recommendations,
        VikunjaTaskService $vikunja,
        TascinxTaskService $tascinx,
    ): RedirectResponse {
        $this->authorize('update', $recommendation);

        if ($recommendation->tascinx_item_id !== null) {
            return back()->with('success', 'A Tascinx card already exists.');
        }

        if ($recommendation->vikunja_task_id !== null) {
            return back()->with('success', "Kanban card #{$recommendation->vikunja_task_id} already exists.");
        }

        $provider = $recommendations->cardProvider($recommendation->team_id);

        if ($provider === null) {
            return back()->with('error', 'No Kanban board is configured.');
        }

        if ($provider === 'tascinx') {
            try {
                $tascinx->createForRecommendation($recommendation);
            } catch (TascinxException $e) {
                report($e);

                return back()->with('error', 'Tascinx did not answer, the card was not created.');
            }

            return back()->with('success', 'Tascinx card created.');
        }

        try {
            $taskId = $vikunja->createForRecommendation($recommendation);
        } catch (VikunjaException $e) {
            report($e);

            return back()->with('error', 'Vikunja did not answer, the card was not created.');
        }

        return back()->with('success', "Kanban card #{$taskId} created.");
    }
}
