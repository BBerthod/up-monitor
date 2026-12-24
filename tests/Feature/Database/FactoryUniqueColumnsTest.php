<?php

namespace Tests\Feature\Database;

use App\Models\BingPageStat;
use App\Models\Monitor;
use App\Models\SeoDaily;
use App\Models\Site;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Models\TrackedKeywordDaily;
use App\Models\VikunjaTaskLink;
use App\Models\WarmSite;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Faker may draw the same value twice. A factory must not rely on luck for a column under
 * a unique constraint, or an unrelated test fails once in a while.
 */
class FactoryUniqueColumnsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{Closure}> */
    public static function factories(): array
    {
        return [
            'monitor' => [fn () => Monitor::factory()->for(Team::factory()->create())],
            'warm site' => [fn () => WarmSite::factory()->for(Team::factory()->create())],
            'vikunja task link' => [fn () => VikunjaTaskLink::factory()->for(Team::factory()->create())],
            'seo daily' => [fn () => SeoDaily::factory()->for(Site::factory()->create())],
            'tracked keyword daily' => [fn () => TrackedKeywordDaily::factory()->for(TrackedKeyword::factory()->create())],
            'bing page stat' => [fn () => BingPageStat::factory()->for(Site::factory()->create())->forPage('https://example.com/a')],
        ];
    }

    #[DataProvider('factories')]
    public function test_rows_of_one_parent_never_collide_when_faker_repeats_itself(Closure $factory): void
    {
        $factory = $factory();

        // More rows than the 20 weeks the Bing factory used to draw from.
        foreach (range(1, 25) as $ignored) {
            fake()->seed(1);
            $factory->create();
        }

        $this->assertSame(25, $factory->newModel()->newQueryWithoutScopes()->count());
    }
}
