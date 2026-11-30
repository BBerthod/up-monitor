<?php

namespace App\Console\Commands;

use App\Enums\KpiSource;
use App\Models\KpiSnapshot;
use App\Models\Site;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

class CheckAffiliateDecisionReadinessCommand extends Command
{
    protected $signature = 'affiliate:decision-check
                            {site : Site ID, alias or primary domain}
                            {--max-age-hours=48 : Maximum acceptable age for every source}';

    protected $description = 'Refuse an affiliate diagnosis until fresh GSC, GA4 and tracking-ID-filtered Amazon evidence exists.';

    public function handle(): int
    {
        $sites = $this->matchingSites((string) $this->argument('site'));

        if ($sites->count() > 1) {
            $this->error('Site name is ambiguous: sites '.$sites->pluck('id')->implode(', ').' match it. Pass the site ID instead.');

            return self::FAILURE;
        }

        $site = $sites->first();

        if ($site === null) {
            $this->error('Unknown site.');

            return self::FAILURE;
        }

        $maxAge = filter_var($this->option('max-age-hours'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 720],
        ]);

        if ($maxAge === false) {
            $this->error('--max-age-hours must be between 1 and 720.');

            return self::FAILURE;
        }

        $checks = [
            'GSC impressions' => $this->latestExact($site, KpiSource::GSC, 'impressions_28d'),
            'GSC clicks' => $this->latestExact($site, KpiSource::GSC, 'clicks_28d'),
            'GA4 users' => $this->latestExact($site, KpiSource::GA4, 'users_28d'),
            'Amazon clicks' => $this->latestPrefix($site, 'clicks_'),
            'Amazon earnings' => $this->latestPrefix($site, 'earnings_'),
        ];

        $amazonTags = $site->amazonTags();
        $ready = $amazonTags !== [];
        $rows = [];

        foreach ($checks as $label => $snapshot) {
            $reason = 'fresh';

            if ($snapshot === null) {
                $ready = false;
                $reason = 'missing';
            } elseif ($snapshot->captured_at->lt(now()->subHours($maxAge))) {
                $ready = false;
                $reason = 'stale';
            } elseif ($snapshot->source === KpiSource::AMAZON) {
                $trackingId = (string) data_get($snapshot->meta, 'tracking_id');

                if ($trackingId === '' || ! in_array($trackingId, $amazonTags, true)) {
                    $ready = false;
                    $reason = 'wrong or unfiltered tracking ID';
                }
            }

            $rows[] = [
                $label,
                $snapshot?->value ?? '—',
                $snapshot?->captured_at?->toIso8601String() ?? '—',
                $reason,
            ];
        }

        $this->table(['Evidence', 'Value', 'Captured at', 'Status'], $rows);

        if (! $ready) {
            $this->error('NOT READY: do not conclude on SEO, traffic or conversion until every source is fresh and Amazon is filtered on the configured tracking ID.');

            return self::FAILURE;
        }

        $this->info('READY: GSC, GA4 and correctly scoped Amazon evidence are fresh enough for an affiliate diagnosis.');

        return self::SUCCESS;
    }

    /**
     * Every site the argument names. A command runs without a team: an alias is
     * only unique within a team and a primary domain is free text, so a name can
     * match the sites of several teams. Only the id names exactly one.
     *
     * @return Collection<int, Site>
     */
    private function matchingSites(string $value): Collection
    {
        if (ctype_digit($value)) {
            return Site::withoutGlobalScopes()->whereKey((int) $value)->get();
        }

        return Site::withoutGlobalScopes()
            ->where(fn ($query) => $query->where('alias', $value)->orWhere('primary_domain', $value))
            ->get();
    }

    private function latestExact(Site $site, KpiSource $source, string $metric): ?KpiSnapshot
    {
        return KpiSnapshot::withoutGlobalScopes()
            ->forSite($site->primary_domain, $site->id)
            ->where('source', $source->value)
            ->where('metric', $metric)
            ->latest('captured_at')
            ->first();
    }

    private function latestPrefix(Site $site, string $metricPrefix): ?KpiSnapshot
    {
        return KpiSnapshot::withoutGlobalScopes()
            ->forSite($site->primary_domain, $site->id)
            ->where('source', KpiSource::AMAZON->value)
            ->where('metric', 'like', $metricPrefix.'%')
            ->latest('captured_at')
            ->first();
    }
}
