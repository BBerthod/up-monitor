<?php

namespace App\Http\Controllers;

use App\Services\SiteRecommendationService;
use App\Services\Tascinx\TascinxAgentDispatcher;
use Inertia\Inertia;
use Inertia\Response;

class WeekController extends Controller
{
    public function index(SiteRecommendationService $recommendations, TascinxAgentDispatcher $agents): Response
    {
        $team = auth()->user()->team;

        if (! $team) {
            return Inertia::render('Week', [
                'summary' => [
                    'problems' => [],
                    'actions' => [],
                    'counts' => ['open_problems' => 0, 'open_actions' => 0, 'open_opportunities' => 0, 'done_last_7_days' => 0],
                    'sites' => [],
                    'last_run' => null,
                ],
                'kanbanEnabled' => false,
                'kanbanProvider' => null,
                'agentEnabled' => false,
            ]);
        }

        $provider = $recommendations->cardProvider($team);

        return Inertia::render('Week', [
            'summary' => $recommendations->weekSummary($team),
            'kanbanEnabled' => $provider !== null,
            'kanbanProvider' => $provider,
            'agentEnabled' => $agents->isEnabledFor($team),
        ]);
    }
}
