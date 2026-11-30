<?php

namespace Database\Factories;

use App\Enums\MilestoneCategory;
use App\Enums\MilestoneOrigin;
use App\Enums\MilestoneStatus;
use App\Models\Site;
use App\Models\SiteMilestone;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

class SiteMilestoneFactory extends Factory
{
    protected $model = SiteMilestone::class;

    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'site_id' => null,
            'occurred_on' => fake()->dateTimeBetween('-90 days', 'now')->format('Y-m-d'),
            'ended_on' => null,
            'category' => MilestoneCategory::CONTENT->value,
            'title' => fake()->sentence(6),
            'detail' => null,
            'expected_metric' => null,
            'source' => null,
            'confidence' => null,
            'origin' => MilestoneOrigin::MANUAL->value,
            'status' => MilestoneStatus::CONFIRMED->value,
            'deploy_event_id' => null,
            'import_key' => null,
        ];
    }

    /** Milestone of a site; the team follows the site. */
    public function forSite(Site $site): static
    {
        return $this->state(fn () => ['team_id' => $site->team_id, 'site_id' => $site->id]);
    }

    public function proposed(): static
    {
        return $this->state(fn () => ['status' => MilestoneStatus::PROPOSED->value]);
    }
}
