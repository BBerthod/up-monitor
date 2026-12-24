<?php

namespace Tests\Feature\Services\Serp;

use App\Models\SerpTask;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\Serp\DataForSeoProvider;
use App\Services\Serp\SerpResultRecorder;
use App\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StoredSerpReplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_replays_all_five_observations_without_losing_organic_rows_or_renumbering_duplicates(): void
    {
        config(['services.dataforseo.login' => 'test', 'services.dataforseo.password' => 'test']);
        Http::preventStrayRequests();
        CircuitBreaker::reset('dataforseo');
        $responses = Http::fakeSequence();
        foreach ([144 => [6, 17, 17], 157 => [null, 17, 15], 145 => [null, 18, 16], 112 => [null, 19, 18], 162 => [null, 18, 18]] as $id => [$position, $organicCount, $uniqueCount]) {
            $fixture = json_decode(file_get_contents(base_path("tests/Fixtures/serp/reconstructed/{$id}.json")), true, flags: JSON_THROW_ON_ERROR);
            $responses->push($fixture);
            $site = Site::factory()->create(['primary_domain' => $id === 112 ? 'jokes.example' : 'riddles.example', 'domains' => []]);
            $keyword = TrackedKeyword::factory()->for($site)->create();
            $task = SerpTask::factory()->for($keyword)->create();
            $serp = app(DataForSeoProvider::class)->fetch('reconstructed-'.$id);
            $snapshot = app(SerpResultRecorder::class)->record($task, $serp);
            $organic = $snapshot->results->where('type', 'organic');
            $this->assertSame($position, $snapshot->position, "keyword {$id}");
            $this->assertCount($organicCount, $organic);
            $this->assertCount($uniqueCount, $organic->unique('url'));
            $this->assertCount(count($fixture['tasks'][0]['result'][0]['items']), $snapshot->results);
        }
    }

    public function test_www_subdomains_and_nonorganic_ownership_do_not_hide_or_invent_organic_positions(): void
    {
        config(['services.dataforseo.login' => 'test', 'services.dataforseo.password' => 'test']);
        Http::preventStrayRequests();
        CircuitBreaker::reset('dataforseo');
        $responses = Http::fakeSequence();
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/serp/reconstructed/144.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach (['riddles.example', 'www.riddles.example', 'blog.riddles.example'] as $domain) {
            $fixture['tasks'][0]['result'][0]['items'][6]['domain'] = $domain;
            // Our image block ranks first in its own group but cannot set the organic rank.
            $fixture['tasks'][0]['result'][0]['items'][7]['domain'] = $domain;
            $responses->push($fixture);
            $site = Site::factory()->create(['primary_domain' => 'www.riddles.example', 'domains' => []]);
            $task = SerpTask::factory()->for(TrackedKeyword::factory()->for($site))->create();
            $snapshot = app(SerpResultRecorder::class)->record($task, app(DataForSeoProvider::class)->fetch('reconstructed-144'));
            $this->assertSame(6, $snapshot->position);
        }
    }
}
