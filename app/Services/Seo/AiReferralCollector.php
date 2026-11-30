<?php

namespace App\Services\Seo;

use App\Models\AiReferralDaily;
use App\Models\Site;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AiReferralCollector
{
    public function __construct(private readonly Ga4ReportClient $reports) {}

    public function collect(Site $site, CarbonInterface $from, CarbonInterface $to): int
    {
        if (empty($site->ga4_property)) {
            return 0;
        }

        $sources = array_values(array_unique(array_map('strtolower', config('monitoring.ai_referrals.sources', []))));

        if ($sources === []) {
            return 0;
        }

        $base = [
            'dateRanges' => [['startDate' => $from->format('Y-m-d'), 'endDate' => $to->format('Y-m-d')]],
            'dimensionFilter' => ['filter' => [
                'fieldName' => 'sessionSource',
                'inListFilter' => ['values' => $sources, 'caseSensitive' => false],
            ]],
        ];
        $totals = $this->reports->report($site, $base + [
            'dimensions' => [['name' => 'date'], ['name' => 'sessionSource']],
            // GA4 renamed conversions to keyEvents; the stored field remains conversions.
            'metrics' => [['name' => 'sessions'], ['name' => 'engagedSessions'], ['name' => 'keyEvents']],
        ]);
        if ($totals === null) {
            return 0;
        }

        $pages = $this->reports->report($site, $base + [
            'dimensions' => [['name' => 'date'], ['name' => 'sessionSource'], ['name' => 'landingPagePlusQueryString']],
            'metrics' => [['name' => 'sessions']],
        ]);

        if ($pages === null) {
            return 0;
        }

        $rows = [];
        // A revised report may omit a previously nonzero source/day entirely.
        foreach ($site->aiReferralDaily()->whereBetween('day', [$from->format('Y-m-d'), $to->format('Y-m-d')])->get() as $existing) {
            $key = $existing->day->format('Y-m-d').'|'.$existing->source;
            $rows[$key] = $this->emptyRow($site, $existing->day->format('Y-m-d'), $existing->source);
        }

        foreach ($totals['rows'] as $row) {
            [$day, $source] = $this->dimensions($row, $sources, $from, $to);
            $key = $day.'|'.$source;
            $rows[$key] ??= $this->emptyRow($site, $day, $source);
            foreach (['sessions', 'engaged_sessions', 'conversions'] as $index => $metric) {
                $rows[$key][$metric] += max(0, (int) round((float) ($row['metricValues'][$index]['value'] ?? 0)));
            }
        }

        $landingPages = [];
        foreach ($pages['rows'] as $row) {
            [$day, $source] = $this->dimensions($row, $sources, $from, $to);
            $path = (string) ($row['dimensionValues'][2]['value'] ?? '(not set)');
            $key = $day.'|'.$source;
            $landingPages[$key][$path] = ($landingPages[$key][$path] ?? 0) + max(0, (int) ($row['metricValues'][0]['value'] ?? 0));
        }

        foreach ($rows as $key => &$row) {
            $paths = $landingPages[$key] ?? [];
            arsort($paths);
            $row['landing_pages'] = json_encode(array_map(
                fn (string $path, int $sessions): array => ['path' => $path, 'sessions' => $sessions],
                array_keys(array_slice($paths, 0, 10, true)),
                array_values(array_slice($paths, 0, 10, true)),
            ), JSON_THROW_ON_ERROR);
        }
        unset($row);

        DB::transaction(function () use ($rows): void {
            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                AiReferralDaily::upsert($chunk, ['site_id', 'day', 'source'], ['sessions', 'engaged_sessions', 'conversions', 'landing_pages', 'updated_at']);
            }
        });

        return count($rows);
    }

    /** @return array{string, string} */
    private function dimensions(array $row, array $sources, CarbonInterface $from, CarbonInterface $to): array
    {
        $rawDay = (string) ($row['dimensionValues'][0]['value'] ?? '');
        $source = strtolower((string) ($row['dimensionValues'][1]['value'] ?? ''));

        if (! preg_match('/^\d{8}$/', $rawDay) || ! in_array($source, $sources, true)) {
            throw new RuntimeException('Invalid GA4 date or source.');
        }

        $day = CarbonImmutable::createFromFormat('!Ymd', $rawDay);

        if ($day->format('Ymd') !== $rawDay || $day->format('Y-m-d') < $from->format('Y-m-d') || $day->format('Y-m-d') > $to->format('Y-m-d')) {
            throw new RuntimeException('GA4 date outside the requested range.');
        }

        return [$day->format('Y-m-d'), $source];
    }

    /** @return array<string, mixed> */
    private function emptyRow(Site $site, string $day, string $source): array
    {
        return [
            'site_id' => $site->id, 'day' => $day, 'source' => $source,
            'sessions' => 0, 'engaged_sessions' => 0, 'conversions' => 0,
            'landing_pages' => null, 'created_at' => now(), 'updated_at' => now(),
        ];
    }
}
