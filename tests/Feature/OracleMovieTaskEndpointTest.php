<?php

namespace Tests\Feature;

use App\Models\MovieSourceTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class OracleMovieTaskEndpointTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = 'oracle-worker-token-'.str_repeat('z', 40);
        config([
            'movie_imports.oracle_worker_token' => $this->token,
            'movie_imports.oracle_task_lease_seconds' => 600,
            'movie_imports.oracle_worker_session_limit' => 1,
        ]);
    }

    public function test_oracle_claims_one_search_task_and_reports_its_attempt(): void
    {
        $task = $this->queuedSearchTask();

        $response = $this->withToken($this->token)->postJson($this->endpoint('/claim'));

        $response->assertOk()
            ->assertJsonPath('task_id', $task->task_id)
            ->assertJsonPath('operation', 'search')
            ->assertJsonPath('request.query', 'joker 2019')
            ->assertJsonPath('attempt', 1);
        $this->assertDatabaseHas('movie_source_tasks', ['task_id' => $task->task_id, 'status' => 'running', 'attempts' => 1]);
    }

    public function test_worker_session_limit_returns_no_second_task_until_the_first_lease_expires(): void
    {
        $first = $this->queuedSearchTask();
        $second = $this->queuedSearchTask('Arrival');
        $this->withToken($this->token)->postJson($this->endpoint('/claim'))->assertOk()->assertJsonPath('task_id', $first->task_id);
        $this->withToken($this->token)->postJson($this->endpoint('/claim'))->assertNoContent();

        MovieSourceTask::query()->whereKey($first->getKey())->update(['lease_expires_at' => now()->subSecond()]);
        $this->withToken($this->token)->postJson($this->endpoint('/claim'))
            ->assertOk()->assertJsonPath('task_id', $first->task_id)->assertJsonPath('attempt', 2);
        $this->assertDatabaseHas('movie_source_tasks', ['task_id' => $second->task_id, 'status' => 'queued']);
    }

    public function test_aflaam_search_json_is_acknowledged_and_stored_without_temporary_media_data(): void
    {
        $task = $this->runningSearchTask();
        $payload = [
            'task_id' => $task->task_id,
            'attempt' => 1,
            'provider' => 'Aflaam',
            'query' => 'joker 2019',
            'search_status' => 'MATCH_FOUND',
            'raw_count' => 1,
            'results' => [[
                'external_id' => '920',
                'title' => 'Joker (2019)',
                'original_title' => 'Joker',
                'year' => 2019,
                'type' => 'movie',
                'description' => 'Arabic description.',
                'poster_url' => 'https://images.aflaam.com/thumb/830x506/uploads/zQJOr.jpeg',
                'original_language' => 'en',
                'subtitle_languages' => ['ar'],
                'source_url' => 'https://aflaam.com/movie/920/joker',
                'quality_options' => [[
                    'quality' => '720p',
                    'displayed_size' => '784.1 MB',
                    'download_page_url' => 'https://aflaam.com/download/6120/920/joker',
                ]],
            ]],
        ];

        $this->withToken($this->token)->postJson($this->endpoint('/'.$task->task_id.'/complete'), $payload)
            ->assertOk()->assertJsonPath('status', 'completed');
        $task->refresh();
        $this->assertSame('Joker (2019)', $task->result_payload['results'][0]['title']);
        $this->assertSame($task->task_id, $task->result_payload['task_id']);
        $this->assertSame('784.1 MB', $task->result_payload['results'][0]['quality_options'][0]['displayed_size']);
        $this->assertSame('completed', $task->status);
    }

    public function test_invalid_search_completion_returns_json_validation_details_and_leaves_the_task_running(): void
    {
        $task = $this->runningSearchTask();

        $this->withToken($this->token)->postJson($this->endpoint('/'.$task->task_id.'/complete'), [
            'task_id' => $task->task_id,
            'attempt' => 1,
            'provider' => 'Aflaam',
            'query' => 'joker 2019',
            'search_status' => 'SEARCHED',
            'raw_count' => 0,
            'results' => [],
        ])->assertUnprocessable()
            ->assertHeader('content-type', 'application/json')
            ->assertJsonValidationErrors(['search_status']);

        $this->assertSame('running', $task->fresh()->status);
    }

    public function test_aflaam_search_completion_requires_the_numeric_detail_url_identifier(): void
    {
        $task = $this->runningSearchTask();
        $result = [
            'title' => 'Joker (2019)',
            'original_title' => 'Joker',
            'year' => 2019,
            'type' => 'movie',
            'source_url' => 'https://aflaam.com/movie/920/joker',
        ];

        $this->withToken($this->token)->postJson($this->endpoint('/'.$task->task_id.'/complete'), [
            'task_id' => $task->task_id,
            'attempt' => 1,
            'provider' => 'Aflaam',
            'query' => 'joker 2019',
            'search_status' => 'MATCH_FOUND',
            'raw_count' => 1,
            'results' => [$result],
        ])->assertUnprocessable()->assertJsonValidationErrors(['results.0.external_id']);

        $result['external_id'] = '921';
        $this->withToken($this->token)->postJson($this->endpoint('/'.$task->task_id.'/complete'), [
            'task_id' => $task->task_id,
            'attempt' => 1,
            'provider' => 'Aflaam',
            'query' => 'joker 2019',
            'search_status' => 'MATCH_FOUND',
            'raw_count' => 1,
            'results' => [$result],
        ])->assertUnprocessable()->assertJsonValidationErrors(['results.0.external_id']);

        $result['external_id'] = '920';
        $this->withToken($this->token)->postJson($this->endpoint('/'.$task->task_id.'/complete'), [
            'task_id' => $task->task_id,
            'attempt' => 1,
            'provider' => 'Aflaam',
            'query' => 'joker 2019',
            'search_status' => 'MATCH_FOUND',
            'raw_count' => 1,
            'results' => [$result],
        ])->assertOk()->assertJsonPath('status', 'completed');

        $this->assertSame('920', $task->fresh()->result_payload['results'][0]['external_id']);
    }

    public function test_search_json_rejects_media_urls_and_stale_worker_attempts(): void
    {
        $task = $this->runningSearchTask();
        $payload = [
            'task_id' => $task->task_id,
            'attempt' => 1,
            'provider' => 'Aflaam',
            'query' => 'joker 2019',
            'search_status' => 'MATCH_FOUND',
            'raw_count' => 1,
            'results' => [[
                'external_id' => '920', 'title' => 'Joker (2019)', 'year' => 2019, 'type' => 'movie',
                'source_url' => 'https://aflaam.com/movie/920/joker',
                'fresh_media_url' => 'https://af2.dl365s.com/video.mp4',
            ]],
        ];
        $this->withToken($this->token)->postJson($this->endpoint('/'.$task->task_id.'/complete'), $payload)->assertUnprocessable();
        $payload['results'][0] = [
            'external_id' => '920', 'title' => 'Joker (2019)', 'year' => 2019, 'type' => 'movie',
            'source_url' => 'https://aflaam.com/movie/920/joker',
        ];
        $payload['attempt'] = 2;
        $this->withToken($this->token)->postJson($this->endpoint('/'.$task->task_id.'/complete'), $payload)->assertConflict();
        $this->assertSame('running', $task->fresh()->status);
    }

    public function test_failed_task_redacts_urls_and_cookie_header_values(): void
    {
        $task = $this->runningSearchTask();
        $this->withToken($this->token)->postJson($this->endpoint('/'.$task->task_id.'/fail'), [
            'task_id' => $task->task_id,
            'attempt' => 1,
            'error_code' => 'SEARCH_FAILED',
            'message' => 'failed at https://aflaam.com/path Cookie: private-token',
        ])->assertOk();

        $this->assertSame('failed', $task->fresh()->status);
        $this->assertStringNotContainsString('private-token', $task->fresh()->error_message);
        $this->assertStringNotContainsString('https://aflaam.com/path', $task->fresh()->error_message);
    }

    public function test_laravel_acknowledges_the_import_dispatch_and_completes_the_resolution_task(): void
    {
        $user = User::factory()->create();
        $task = MovieSourceTask::query()->create([
            'task_id' => (string) Str::uuid(),
            'user_id' => $user->getKey(),
            'operation' => 'resolve',
            'status' => 'running',
            'attempts' => 1,
            'lease_expires_at' => now()->addMinutes(5),
            'request_payload' => ['source_url' => 'https://aflaam.com/movie/920/joker'],
        ]);

        $this->withToken($this->token)->postJson($this->endpoint('/'.$task->task_id.'/complete'), [
            'task_id' => $task->task_id,
            'attempt' => 1,
            'accepted' => true,
            'import_id' => 45,
            'queue_status' => 'queued',
        ])->assertOk()->assertJsonPath('status', 'completed');

        $this->assertSame('completed', $task->fresh()->status);
        $this->assertSame(45, $task->fresh()->result_payload['import_id']);
    }

    public function test_worker_authentication_is_required(): void
    {
        $this->postJson($this->endpoint('/claim'))->assertUnauthorized();
        $this->withToken('invalid')->postJson($this->endpoint('/claim'))->assertUnauthorized();
    }

    public function test_worker_heartbeat_reports_active_aflaam_phase_and_updates_task(): void
    {
        $task = $this->runningSearchTask();

        $this->withToken($this->token)->postJson($this->endpoint('/heartbeat'), [
            'task_id' => $task->task_id,
            'phase' => 'searching_aflaam',
        ])->assertOk()->assertJsonPath('acknowledged', true);

        $this->assertSame('searching_aflaam', $task->fresh()->phase);
        $this->assertNotNull(Cache::get('movie-source:oracle-worker-heartbeat'));
    }

    private function queuedSearchTask(string $query = 'joker 2019'): MovieSourceTask
    {
        $user = User::factory()->create();

        return MovieSourceTask::query()->create([
            'task_id' => (string) Str::uuid(),
            'user_id' => $user->getKey(),
            'operation' => 'search',
            'status' => 'queued',
            'request_payload' => ['query' => $query],
        ]);
    }

    private function runningSearchTask(): MovieSourceTask
    {
        $task = $this->queuedSearchTask();
        $task->update(['status' => 'running', 'attempts' => 1, 'lease_expires_at' => now()->addMinutes(5)]);

        return $task;
    }

    private function endpoint(string $suffix = ''): string
    {
        return 'https://friends.test/api/internal/oracle/v1/tasks'.$suffix;
    }
}
