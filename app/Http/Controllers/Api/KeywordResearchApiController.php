<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\KeywordResearchRequest;
use App\Http\Requests\ListKeywordResearchRequest;
use App\Models\KeywordResearch;
use App\Services\DataForSeo\DataForSeoBudgetExceeded;
use App\Services\Keywords\KeywordResearchService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class KeywordResearchApiController extends Controller
{
    public function __construct(private KeywordResearchService $researches) {}

    public function store(KeywordResearchRequest $request): JsonResponse
    {
        $teamId = (int) $request->user()->team_id;
        $query = $request->researchQuery();
        $estimate = $this->researches->estimateUsd($query);

        if ($request->boolean('dry_run')) {
            $cached = $this->researches->cached($teamId, $query);
            $budget = $this->researches->budget($teamId);

            return response()->json(['data' => [
                'dry_run' => true,
                'cached_research_id' => $cached?->id,
                // Highest cost of the call; nothing would be paid when a stored research answers.
                'estimate_usd' => KeywordResearchService::money($cached === null ? $estimate : 0.0),
                'fits_budget' => $cached !== null || $estimate <= (float) $budget['remaining_usd'],
                'budget' => $budget,
            ]]);
        }

        if (! $this->researches->isConfigured()) {
            return response()->json(['message' => 'DataForSEO is not configured.'], 503);
        }

        try {
            ['research' => $research, 'source' => $source] = $this->researches->research($teamId, $request->siteId(), $query);
        } catch (DataForSeoBudgetExceeded) {
            return response()->json(['message' => 'Monthly DataForSEO research budget exceeded.',
                'estimate_usd' => KeywordResearchService::money($estimate), 'budget' => $this->researches->budget($teamId)], 429);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'The same research is already running; retry shortly.'], 409);
        } catch (RuntimeException $e) {
            // SerpRequestRefused included. A lost reply is already in the ledger at its estimate.
            Log::channel('serp')->warning('Keyword research failed', ['team_id' => $teamId, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'DataForSEO keyword research failed.'], 502);
        }

        return response()->json(['data' => $this->present($research, $source, $teamId)]);
    }

    public function show(ListKeywordResearchRequest $request, int $research): JsonResponse
    {
        $teamId = (int) $request->user()->team_id;
        $model = KeywordResearch::query()->with('spend')->where('team_id', $teamId)->findOrFail($research);

        return response()->json(['data' => $this->present($model, 'cache', $teamId)]);
    }

    public function index(ListKeywordResearchRequest $request): JsonResponse
    {
        $rows = KeywordResearch::query()->with('spend')->where('team_id', (int) $request->user()->team_id)
            ->when($request->filled('site_id'), fn ($q) => $q->where('site_id', $request->integer('site_id')))
            ->orderByDesc('checked_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 25))->withQueryString()
            ->through(fn (KeywordResearch $research): array => $this->researches->describe($research)
                + ['cost_usd' => $research->spend?->cost_usd]);

        return JsonResource::collection($rows)->response();
    }

    /** @return array<string, mixed> */
    private function present(KeywordResearch $research, string $source, int $teamId): array
    {
        // A research served from storage costs nothing to this call; cost_paid_usd keeps what it cost when run.
        $paid = $research->spend?->cost_usd;

        return ['research_id' => $research->id, 'source' => $source]
            + $this->researches->describe($research)
            + [
                'cost_usd' => $source === 'live' ? KeywordResearchService::money((float) $paid) : KeywordResearchService::money(0.0),
                'cost_paid_usd' => $paid,
                'budget' => $this->researches->budget($teamId),
                'keywords' => $this->researches->keywords($research),
            ];
    }
}
