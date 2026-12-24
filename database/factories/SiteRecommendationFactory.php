<?php

namespace Database\Factories;

use App\Enums\RecommendationKind;
use App\Enums\RecommendationLevel;
use App\Enums\RecommendationStatus;
use App\Models\Site;
use App\Models\SiteRecommendation;
use App\Models\Team;
use App\Services\SiteRecommendationService;
use Illuminate\Database\Eloquent\Factories\Factory;

class SiteRecommendationFactory extends Factory
{
    protected $model = SiteRecommendation::class;

    public function definition(): array
    {
        $title = fake()->unique()->sentence(6);
        $seen = now()->toDateString();

        return [
            'team_id' => Team::factory(),
            'site_id' => Site::factory(),
            'kind' => RecommendationKind::PROBLEM->value,
            'facet' => 'technical',
            'title' => $title,
            'title_key' => SiteRecommendationService::normalizeTitle($title),
            'detail' => null,
            'evidence' => null,
            'impact' => RecommendationLevel::MEDIUM->value,
            'effort' => RecommendationLevel::MEDIUM->value,
            'status' => RecommendationStatus::OPEN->value,
            'status_changed_at' => null,
            'first_seen_on' => $seen,
            'last_seen_on' => $seen,
            'source_run_id' => null,
            'vikunja_task_id' => null,
        ];
    }

    /** Recommendation of a site; the team follows the site. */
    public function forSite(Site $site): static
    {
        return $this->state(fn () => ['team_id' => $site->team_id, 'site_id' => $site->id]);
    }

    public function kind(RecommendationKind $kind): static
    {
        return $this->state(fn () => ['kind' => $kind->value]);
    }

    public function done(): static
    {
        return $this->state(fn () => [
            'status' => RecommendationStatus::DONE->value,
            'status_changed_at' => now(),
        ]);
    }

    public function dismissed(): static
    {
        return $this->state(fn () => [
            'status' => RecommendationStatus::DISMISSED->value,
            'status_changed_at' => now(),
        ]);
    }

    public function impact(?RecommendationLevel $level): static
    {
        return $this->state(fn () => ['impact' => $level?->value]);
    }

    public function effort(?RecommendationLevel $level): static
    {
        return $this->state(fn () => ['effort' => $level?->value]);
    }

    public function seenOn(string $date, ?string $firstSeen = null): static
    {
        return $this->state(fn () => ['last_seen_on' => $date, 'first_seen_on' => $firstSeen ?? $date]);
    }
}
