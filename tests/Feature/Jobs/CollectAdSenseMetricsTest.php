<?php

namespace Tests\Feature\Jobs;

use App\Jobs\CollectAdSenseMetrics;
use App\Models\Site;
use App\Services\AdSenseCollector;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class CollectAdSenseMetricsTest extends TestCase
{
    public function test_unavailable_page_report_is_logged_without_failing_the_job(): void
    {
        $site = new Site(['primary_domain' => 'example.com']);
        $site->id = 123;
        $collector = $this->mock(AdSenseCollector::class);
        $collector->shouldReceive('collectForSite')->once()->with($site)->andReturn(0);
        $collector->shouldReceive('collectPageRevenue')->once()->andReturnNull();
        Log::spy();

        (new CollectAdSenseMetrics($site))->handle($collector);

        Log::shouldHaveReceived('warning')->with('AdSense page collection unavailable', ['site_id' => 123])->once();
        Log::shouldHaveReceived('info')->once();
    }
}
