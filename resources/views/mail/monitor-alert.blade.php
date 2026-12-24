<x-mail::message>
@if ($event === 'flapping' || $event === 'stable')
# [Up] {{ $payload['message'] }}

**URL:** {{ $payload['monitor']['url'] }}
@else
# [Up] {{ $payload['monitor']['name'] }} is {{ $event === 'down' ? 'Down' : 'Up' }}

**URL:** {{ $payload['monitor']['url'] }}

@if ($event === 'down')
**Cause:** {{ $payload['incident']['cause'] }}
@if (! empty($payload['check']))
**Status Code:** {{ $payload['check']['status_code'] }}
**Response Time:** {{ $payload['check']['response_time_ms'] }}ms
@endif
@else
The monitor is back online.

**Incident started at:** {{ $payload['incident']['started_at'] }}
@endif
@endif

<x-mail::button :url="route('monitors.show', $payload['monitor']['id'])">
View Monitor
</x-mail::button>

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
