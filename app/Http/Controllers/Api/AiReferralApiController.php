<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListAiReferralsRequest;
use App\Models\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class AiReferralApiController extends Controller
{
    public function __invoke(ListAiReferralsRequest $request, Site $site): JsonResponse
    {
        $rows = $site->aiReferralDaily()
            ->whereBetween('day', [$request->fromDate()->toDateString(), $request->toDate()->toDateString()])
            ->orderBy('day')->orderBy('source')->get();

        if ($request->input('group', 'day') === 'source') {
            $data = $rows->groupBy('source')->map(fn (Collection $items, string $source): array => [
                'source' => $source,
            ] + $this->totals($items))->sortByDesc('sessions')->values();
        } else {
            $data = $rows->groupBy(fn ($row) => $row->day->toDateString())
                ->map(fn (Collection $items, string $day): array => [
                    'day' => $day,
                    'sources' => $items->map(fn ($row): array => [
                        'source' => $row->source,
                        'sessions' => $row->sessions,
                        'engaged_sessions' => $row->engaged_sessions,
                        'conversions' => $row->conversions,
                        'landing_pages' => $row->landing_pages ?? [],
                    ])->values()->all(),
                ] + $this->totals($items))->values();
        }

        return response()->json(['data' => $data]);
    }

    private function totals(Collection $items): array
    {
        $pages = [];
        foreach ($items as $item) {
            foreach ($item->landing_pages ?? [] as $page) {
                $pages[$page['path']] = ($pages[$page['path']] ?? 0) + $page['sessions'];
            }
        }
        arsort($pages);

        return [
            'sessions' => (int) $items->sum('sessions'),
            'engaged_sessions' => (int) $items->sum('engaged_sessions'),
            'conversions' => (int) $items->sum('conversions'),
            'landing_pages' => array_map(
                fn (string $path, int $sessions): array => ['path' => $path, 'sessions' => $sessions],
                array_keys($pages), array_values($pages),
            ),
        ];
    }
}
