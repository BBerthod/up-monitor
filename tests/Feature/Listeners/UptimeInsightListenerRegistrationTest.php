<?php

namespace Tests\Feature\Listeners;

use App\Events\IncidentConfirmed;
use App\Events\IncidentCreated;
use App\Events\IncidentResolved;
use App\Listeners\CreateUptimeInsight;
use App\Listeners\ResolveUptimeInsight;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Laravel discovers the listeners of app/Listeners on its own. A manual
 * Event::listen() on top of it queued each uptime listener twice per event:
 * two workers then raced, mirrored an incident into two insights and closed
 * only one of them on resolution.
 */
class UptimeInsightListenerRegistrationTest extends TestCase
{
    public function test_each_uptime_listener_is_registered_once(): void
    {
        $this->assertSame(1, $this->registrations(IncidentConfirmed::class, CreateUptimeInsight::class));
        $this->assertSame(0, $this->registrations(IncidentCreated::class, CreateUptimeInsight::class));
        $this->assertSame(1, $this->registrations(IncidentResolved::class, ResolveUptimeInsight::class));
    }

    private function registrations(string $event, string $listener): int
    {
        $raw = Event::getRawListeners()[$event] ?? [];

        return count(array_filter(
            $raw,
            fn ($l): bool => is_string($l) && ($l === $listener || str_starts_with($l, $listener.'@')),
        ));
    }
}
