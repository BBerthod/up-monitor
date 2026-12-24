<?php

namespace App\Services\Seo;

use App\Models\SearchEngineUpdate;
use App\Support\CircuitBreaker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class GoogleSearchStatusSync
{
    public function sync(): int
    {
        $key = 'google-search-status';

        if (CircuitBreaker::isOpen($key)) {
            return 0;
        }

        try {
            $feed = Http::timeout(20)->get(config('monitoring.search_updates.google_feed_url'))->throw()->json();

            if (! is_array($feed) || ! array_is_list($feed)) {
                throw new RuntimeException('Expected an incident list.');
            }

            $rows = [];
            foreach ($feed as $incident) {
                if (! is_array($incident) || ! isset($incident['service_name'])) {
                    throw new RuntimeException('Invalid incident.');
                }

                if ($incident['service_name'] !== 'Ranking') {
                    continue;
                }

                Validator::make($incident, [
                    'id' => ['required', 'string', 'max:64'],
                    'external_desc' => ['required', 'string', 'max:255'],
                    'begin' => ['required', 'date'],
                    'end' => ['sometimes', 'nullable', 'date', 'after_or_equal:begin'],
                    'uri' => ['sometimes', 'nullable', 'string', 'max:1900'],
                ])->validate();

                $name = $incident['external_desc'];
                $kind = 'other';
                foreach (['core', 'spam', 'discover'] as $candidate) {
                    if (preg_match('/\b'.$candidate.'\b/i', $name)) {
                        $kind = $candidate;
                        break;
                    }
                }

                $rows[] = [
                    'engine' => 'google',
                    'external_id' => $incident['id'],
                    'name' => $name,
                    'kind' => $kind,
                    'service' => 'Ranking',
                    'started_at' => CarbonImmutable::parse($incident['begin'])->utc(),
                    'ended_at' => isset($incident['end']) ? CarbonImmutable::parse($incident['end'])->utc() : null,
                    'source_url' => isset($incident['uri']) ? 'https://status.search.google.com/'.ltrim($incident['uri'], '/') : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if ($rows !== []) {
                SearchEngineUpdate::upsert($rows, ['engine', 'external_id'], ['name', 'kind', 'service', 'started_at', 'ended_at', 'source_url', 'updated_at']);
            }

            CircuitBreaker::recordSuccess($key);

            return count($rows);
        } catch (Throwable $e) {
            CircuitBreaker::recordFailure($key);
            Log::warning('GoogleSearchStatusSync: sync failed', ['error' => $e->getMessage()]);

            return 0;
        }
    }
}
