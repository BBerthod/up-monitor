<?php

namespace App\Events;

use App\Models\MonitorIncident;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An incident has lasted long enough to be a real outage: `alert_after_failures`
 * consecutive failures, 3 slow responses, a failing functional check, or the same failure
 * on several sites at once (CheckService::confirmSharedOutage).
 *
 * Internal (not broadcast). IncidentCreated still fires on the very first failure for
 * the realtime UI. This one is independent of what NotificationService decides (deploy
 * window, server correlation, flap mute): a confirmed outage always reaches the inbox.
 */
class IncidentConfirmed
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public MonitorIncident $incident
    ) {}
}
