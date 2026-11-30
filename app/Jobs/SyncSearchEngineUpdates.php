<?php

namespace App\Jobs;

use App\Services\Seo\GoogleSearchStatusSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncSearchEngineUpdates implements ShouldQueue
{
    use Queueable;

    public function handle(GoogleSearchStatusSync $sync): void
    {
        $sync->sync();
    }
}
