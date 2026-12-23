<?php

namespace Tests\Feature;

use App\Models\MovieSourceTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\TestCase;

class MovieImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_aflaam_is_the_only_registered_provider(): void
    {
        $this->assertSame('Aflaam', config('movie_imports.provider'));
        $this->assertSame(['aflaam.com'], config('movie_imports.provider_hosts'));
    }

    public function test_search_queues_an_oracle_task_and_does_not_run_local_browser_code(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'joker 2019']));

        $response->assertRedirect();
        $task = MovieSourceTask::query()->firstOrFail();
        $this->assertSame('search', $task->operation);
        $this->assertSame('queued', $task->status);
        $this->assertSame(['query' => 'joker 2019'], $task->request_payload);
        $this->assertStringContainsString($task->task_id, $response->headers->get('Location'));
        $this->actingAs($admin)->get(route('admin.library.movies.source-search', [
            'title' => 'joker 2019',
            'task_id' => $task->task_id,
        ]))->assertOk()->assertSee('Queued')->assertSee('Task status');
    }

    public function test_completed_aflaam_search_json_is_shown_in_the_review_results_page(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $task = $this->completedSearchTask($admin);

        $response = $this->actingAs($admin)->get(route('admin.library.movies.source-search', [
            'title' => 'joker 2019', 'task_id' => $task->task_id,
        ]));

        $response->assertOk()->assertSee('Joker (2019)')->assertSee('Metadata from Aflaam')
            ->assertSee('720p 784.1 MB')->assertSee('Subtitles: ar')->assertSee('Media is checked during import')
            ->assertSee('AFLAAM');
    }

    public function test_select_shows_aflaam_quality_and_store_queues_oracle_resolution_without_media_url(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $candidate = $this->candidate();
        $token = Crypt::encryptString(json_encode($candidate, JSON_THROW_ON_ERROR));

        $this->actingAs($admin)->post(route('admin.library.movies.source-select'), ['candidate' => $token])
            ->assertOk()->assertSee('720p · 784.1 MB')->assertSee('Aflaam movie details');
        $response = $this->actingAs($admin)->from(route('admin.library.movies.create'))
            ->post(route('admin.library.movies.import'), ['candidate' => $token, 'variant' => 0]);

        $response->assertOk();
        $task = MovieSourceTask::query()->where('operation', 'resolve')->firstOrFail();
        $this->assertSame('queued', $task->status);
        $this->assertSame('Aflaam', $task->request_payload['provider']);
        $this->assertSame('720p', $task->request_payload['preferred_quality']);
        $this->assertSame('https://aflaam.com/movie/920/joker', $task->request_payload['source_url']);
        $this->assertArrayNotHasKey('fresh_media_url', $task->request_payload);
        $this->assertArrayNotHasKey('cookie', $task->request_payload);
    }

    public function test_global_single_search_lock_rejects_another_search_while_oracle_task_is_active(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->completedSearchTask($admin, 'Arrival', 'failed');
        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'joker 2019']))->assertRedirect();
        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'Arrival']))->assertStatus(409);
        $this->assertDatabaseCount('movie_source_tasks', 2);
    }

    public function test_failed_search_releases_the_global_lock_for_the_next_search_immediately(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $failed = $this->completedSearchTask($admin, 'Arrival', 'failed');
        $next = $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'joker 2019']))
            ->assertRedirect();

        $this->assertSame('failed', $failed->status);
        $this->assertStringContainsString('task_id=', $next->headers->get('Location'));
        $this->assertDatabaseCount('movie_source_tasks', 2);
    }

    public function test_task_status_is_private_to_its_owner(): void
    {
        $owner = User::factory()->create(['is_admin' => true]);
        $other = User::factory()->create(['is_admin' => true]);
        $task = MovieSourceTask::query()->create([
            'task_id' => (string) Str::uuid(),
            'user_id' => $owner->getKey(),
            'operation' => 'search',
            'status' => 'queued',
            'request_payload' => ['query' => 'joker'],
        ]);

        $this->actingAs($other)->getJson(route('admin.library.movies.source-tasks.show', $task->task_id))->assertNotFound();
    }

    public function test_task_status_reports_oracle_worker_offline_without_failing_the_queued_task(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $task = MovieSourceTask::query()->create([
            'task_id' => (string) Str::uuid(),
            'user_id' => $admin->getKey(),
            'operation' => 'search',
            'status' => 'queued',
            'request_payload' => ['query' => 'joker 2019'],
        ]);
        Cache::forget('movie-source:oracle-worker-heartbeat');

        $this->actingAs($admin)->getJson(route('admin.library.movies.source-tasks.show', $task->task_id))
            ->assertOk()->assertJsonPath('status', 'queued')->assertJsonPath('worker_online', false);
        $this->assertSame('queued', $task->fresh()->status);
    }

    private function completedSearchTask(User $user, string $query = 'joker 2019', string $status = 'completed'): MovieSourceTask
    {
        return MovieSourceTask::query()->create([
            'task_id' => (string) Str::uuid(),
            'user_id' => $user->getKey(),
            'operation' => 'search',
            'status' => $status,
            'request_payload' => ['query' => $query],
            'result_payload' => $status === 'completed' ? [
                'provider' => 'Aflaam', 'query' => $query, 'search_status' => 'MATCH_FOUND', 'raw_count' => 1,
                'results' => [$this->candidate()],
            ] : null,
        ]);
    }

    /** @return array<string, mixed> */
    private function candidate(): array
    {
        return [
            'provider' => 'Aflaam',
            'external_id' => '920',
            'title' => 'Joker (2019)',
            'original_title' => 'Joker',
            'year' => 2019,
            'type' => 'movie',
            'description' => 'Arthur Fleck story.',
            'poster_url' => 'https://images.aflaam.com/thumb/830x506/uploads/zQJOr.jpeg',
            'original_language' => 'en',
            'subtitle_languages' => ['ar'],
            'source_url' => 'https://aflaam.com/movie/920/joker',
            'quality_options' => [[
                'quality' => '720p',
                'displayed_size' => '784.1 MB',
                'download_page_url' => 'https://aflaam.com/download/6120/920/joker',
            ]],
        ];
    }
}
