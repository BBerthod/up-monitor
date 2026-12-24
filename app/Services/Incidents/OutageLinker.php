<?php

namespace App\Services\Incidents;

use Illuminate\Support\Carbon;

/**
 * Decides which facts may be put side by side with an outage, and words them.
 *
 * A fact is kept only when a relation recorded in the database ties it to the
 * outage (same site, same application, same server) and when it came first, by
 * an hour at most. Being close in time is never enough. The wording states two
 * dated facts and the gap between them; it never names a cause.
 *
 * A server is a weak relation, since dozens of sites can share one: it only
 * counts when more than half of the sites monitored on it went down together.
 */
class OutageLinker
{
    /** How long before an outage a related event is still worth quoting. */
    public const LEAD_MINUTES = 60;

    /** Outages of one server starting within this span fell together. */
    public const TOGETHER_MINUTES = 15;

    public const MAX_FACTS = 3;

    /**
     * @param  list<array{id: int, name: string, started_at: Carbon, site_id: ?int, server_id: ?int}>  $outages
     * @param  array<int, list<array{at: Carbon, text: string}>>  $leads  outage id => events tied to its site or application
     * @param  array<int, array{name: string, sites: int, breaches: list<array{at: ?Carbon, until: ?Carbon, text: string}>}>  $servers  by server id; a null start is unknown, and never quoted
     * @return list<array{text: string, outages: list<int>, server_id: ?int}>
     */
    public function facts(array $outages, array $leads, array $servers): array
    {
        $facts = [];

        foreach (collect($outages)->whereNotNull('server_id')->whereNotNull('site_id')->groupBy('server_id') as $serverId => $group) {
            $server = $servers[$serverId] ?? null;
            $cluster = $this->largestCluster($group->sortBy('started_at')->values()->all());
            $down = collect($cluster)->unique('site_id')->count();

            if ($server === null || $down * 2 <= $server['sites']) {
                continue;
            }

            $first = $cluster[0]['started_at'];
            $breach = $this->closest(array_filter(
                $server['breaches'],
                fn (array $b): bool => $b['at'] !== null && ($b['until'] === null || $b['until']->gte($first)),
            ), $first);

            if ($down === 1) {
                // The only site of its server: what happens to the server is the site's own history.
                if ($breach !== null) {
                    $leads[$cluster[0]['id']][] = $breach;
                }

                continue;
            }

            $who = $down >= $server['sites'] ? "All {$down} sites" : "{$down} of the {$server['sites']} sites";
            $spread = $first->diffInSeconds(collect($cluster)->last()['started_at']);
            $text = "{$who} on {$server['name']} had a monitor go down within ".$this->span((int) max(60, ceil($spread / 60) * 60));
            $text .= $breach === null ? '.' : ', the first one '.$this->after($breach['at'], $first)." {$breach['text']}.";

            $facts[] = ['text' => $text, 'outages' => array_column($cluster, 'id'), 'server_id' => (int) $serverId];
        }

        usort($facts, fn (array $a, array $b): int => count($b['outages']) <=> count($a['outages']));

        // One sentence per site, about its first outage with a related event; the most recent site first.
        $bySite = [];
        foreach (collect($outages)->sortBy('started_at') as $outage) {
            $lead = $this->closest($leads[$outage['id']] ?? [], $outage['started_at']);
            if ($lead === null) {
                continue;
            }

            $key = $outage['site_id'] ?? 'm'.$outage['id'];
            $bySite[$key] ??= [
                'text' => "{$outage['name']} went down ".$this->after($lead['at'], $outage['started_at'])." {$lead['text']}.",
                'outages' => [],
                'server_id' => null,
            ];
            $bySite[$key]['outages'][] = $outage['id'];
        }

        return [...$facts, ...array_reverse(array_values($bySite))];
    }

    /**
     * The event that came last before the outage.
     *
     * @param  array<int, array{at: Carbon, text: string}>  $events
     * @return array{at: Carbon, text: string}|null
     */
    private function closest(array $events, Carbon $start): ?array
    {
        return collect($events)
            ->filter(fn (array $e): bool => $e['at']->lte($start) && $e['at']->gte($start->copy()->subMinutes(self::LEAD_MINUTES)))
            ->sortByDesc('at')
            ->first();
    }

    /**
     * The largest group of outages that started within TOGETHER_MINUTES of its first one.
     *
     * @param  non-empty-list<array{site_id: ?int, started_at: Carbon}>  $sorted
     * @return non-empty-list<array{id: int, site_id: ?int, started_at: Carbon}>
     */
    private function largestCluster(array $sorted): array
    {
        $best = [];
        $bestSites = 0;

        foreach ($sorted as $i => $first) {
            $limit = $first['started_at']->copy()->addMinutes(self::TOGETHER_MINUTES);
            $cluster = array_values(array_filter(
                array_slice($sorted, $i),
                fn (array $o): bool => $o['started_at']->lte($limit),
            ));
            $sites = count(array_unique(array_column($cluster, 'site_id')));

            if ($sites > $bestSites) {
                [$best, $bestSites] = [$cluster, $sites];
            }
        }

        return $best;
    }

    private function after(Carbon $event, Carbon $outage): string
    {
        $seconds = (int) $event->diffInSeconds($outage);

        return $seconds < 60 ? 'less than a minute after' : $this->span($seconds).' after';
    }

    private function span(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);

        return match (true) {
            $minutes >= 60 => '1 hour',
            $minutes === 1 => '1 minute',
            default => "{$minutes} minutes",
        };
    }
}
