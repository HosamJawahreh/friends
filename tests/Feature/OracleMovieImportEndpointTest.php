<?php

namespace Tests\Feature;

use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use App\Models\MovieSourceTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OracleMovieImportEndpointTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = 'movie-import-token-x'.str_repeat('y', 40);
        $owner = User::factory()->create();
        config([
            'movie_imports.oracle_import_token' => $this->token,
            'movie_imports.oracle_import_user_id' => $owner->getKey(),
            'movie_imports.authorized_media_hosts' => ['af2.dl365s.com'],
        ]);
    }

    public function test_authenticated_https_payload_creates_one_aflaam_import_job_with_scoped_headers(): void
    {
        Queue::fake();
        $payload = $this->payload();
        $this->createResolveTask($payload);

        $response = $this->withToken($this->token)->postJson($this->endpoint(), $payload);

        $response->assertAccepted()
            ->assertJsonPath('accepted', true)
            ->assertJsonPath('queue_status', 'queued')
            ->assertJsonPath('duplicate', false)
            ->assertJsonPath('task_id', $payload['task_id']);
        $this->assertDatabaseHas('movie_imports', [
            'title' => 'Joker (2019)',
            'source' => 'Aflaam',
            'idempotency_key' => $payload['idempotency_key'],
        ]);
        $import = MovieImport::query()->firstOrFail();
        $metadata = json_encode($import->source_metadata, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($payload['fresh_media_url'], $metadata);
        $this->assertStringNotContainsString($payload['cookie'], $metadata);
        $this->assertSame(['Crime', 'Drama'], $import->source_metadata['genres']);
        $this->assertSame(['Todd Phillips'], $import->source_metadata['director']);
        $this->assertSame(['Joaquin Phoenix'], $import->source_metadata['cast']);
        $this->assertSame(['ar'], $import->source_metadata['subtitle_languages']);
        $this->assertSame('Joker.2019.720p.BluRay.aflaam.com.mp4', $import->source_metadata['selected_filename']);
        $this->assertSame('af2.dl365s.com', $import->source_metadata['selected_server']);
        Queue::assertPushed(ImportMovie::class, fn (ImportMovie $job): bool => $job->importId === $import->getKey()
            && $job->resolvedVariant['url'] === $payload['fresh_media_url']
            && $job->resolvedVariant['quality'] === '720p'
            && $job->resolvedVariant['server'] === 'af2.dl365s.com'
            && $job->resolvedVariant['filename'] === 'Joker.2019.720p.BluRay.aflaam.com.mp4'
            && $job->resolvedVariant['referer'] === $payload['download_referer']
            && $job->resolvedVariant['user_agent'] === $payload['user_agent']
            && $job->resolvedVariant['cookie_host'] === 'af2.dl365s.com'
            && $job->resolvedVariant['supports_range'] === true
        );
    }

    public function test_same_idempotency_key_returns_existing_import_without_dispatching_a_duplicate(): void
    {
        Queue::fake();
        $payload = $this->payload();
        $this->createResolveTask($payload);
        $first = $this->withToken($this->token)->postJson($this->endpoint(), $payload)->assertAccepted();
        $second = $this->withToken($this->token)->postJson($this->endpoint(), $payload)
            ->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame($first->json('import_id'), $second->json('import_id'));
        $this->assertDatabaseCount('movie_imports', 1);
        Queue::assertPushed(ImportMovie::class, 1);
    }

    public function test_missing_or_invalid_bearer_token_is_rejected(): void
    {
        $payload = $this->payload();
        $this->createResolveTask($payload);
        $this->postJson($this->endpoint(), $payload)->assertUnauthorized();
        $this->withToken('invalid-token')->postJson($this->endpoint(), $payload)->assertUnauthorized();
        $this->assertDatabaseCount('movie_imports', 0);
    }

    public function test_insecure_http_is_rejected_before_payload_processing(): void
    {
        $payload = $this->payload();
        $this->createResolveTask($payload);
        $this->call('POST', '/api/internal/oracle/v1/movie-imports', $payload, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'CONTENT_TYPE' => 'application/json',
        ])->assertBadRequest();
    }

    public function test_unapproved_media_hosts_wrong_cookie_scope_and_mismatched_server_are_rejected(): void
    {
        $payload = $this->payload();
        $this->createResolveTask($payload);
        $payload['fresh_media_url'] = 'https://127.0.0.1/private.mp4';
        $this->withToken($this->token)->postJson($this->endpoint(), $payload)->assertUnprocessable();

        $payload = $this->payload();
        $payload['cookie_host'] = 'aflaam.com';
        $this->withToken($this->token)->postJson($this->endpoint(), $payload)->assertUnprocessable();

        $payload = $this->payload();
        $payload['server'] = 'other.af2.dl365s.com';
        $this->withToken($this->token)->postJson($this->endpoint(), $payload)->assertUnprocessable();
        $this->assertDatabaseCount('movie_imports', 0);
    }

    public function test_stale_or_wrong_task_attempt_is_rejected(): void
    {
        $payload = $this->payload();
        $this->createResolveTask($payload, 2);
        $this->withToken($this->token)->postJson($this->endpoint(), $payload)->assertConflict();
        $this->assertDatabaseCount('movie_imports', 0);
    }

    public function test_failed_import_retry_is_requeued_with_a_fresh_variant(): void
    {
        Queue::fake();
        $payload = $this->payload();
        $owner = User::query()->findOrFail(config('movie_imports.oracle_import_user_id'));
        $import = MovieImport::query()->create([
            'user_id' => $owner->getKey(),
            'title' => 'Joker (2019)',
            'description' => 'Previous attempt.',
            'source' => 'Aflaam',
            'source_url' => $payload['source_url'],
            'status' => 'failed',
            'idempotency_key' => $payload['idempotency_key'],
        ]);
        $payload['existing_import_id'] = $import->getKey();
        $this->createResolveTask($payload);

        $this->withToken($this->token)->postJson($this->endpoint(), $payload)
            ->assertAccepted()->assertJsonPath('duplicate', false);

        $this->assertSame('queued', $import->fresh()->status);
        Queue::assertPushed(ImportMovie::class, 1);
    }

    public function test_filename_paths_and_unconfigured_owner_are_rejected(): void
    {
        $payload = $this->payload();
        $this->createResolveTask($payload);
        $payload['filename'] = '../Joker.mp4';
        $this->withToken($this->token)->postJson($this->endpoint(), $payload)->assertUnprocessable();

        config(['movie_imports.oracle_import_user_id' => null]);
        $payload = $this->payload();
        $this->withToken($this->token)->postJson($this->endpoint(), $payload)->assertServiceUnavailable();
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'task_id' => 'a31dbe42-b432-4d0b-9a5e-4b8200149fc2',
            'attempt' => 1,
            'provider' => 'Aflaam',
            'external_id' => '920',
            'source_url' => 'https://aflaam.com/movie/920/joker',
            'title' => 'Joker',
            'original_title' => 'Joker',
            'year' => 2019,
            'description' => 'Arthur Fleck story.',
            'poster_url' => 'https://images.aflaam.com/thumb/830x506/uploads/zQJOr.jpeg',
            'genres' => ['Crime', 'Drama'],
            'director' => ['Todd Phillips'],
            'writers' => ['Todd Phillips', 'Scott Silver'],
            'cast' => ['Joaquin Phoenix'],
            'imdb_rating' => 8.5,
            'original_language' => 'en',
            'subtitle_languages' => ['ar'],
            'selected_quality' => '720p',
            'server' => 'af2.dl365s.com',
            'filename' => 'Joker.2019.720p.BluRay.aflaam.com.mp4',
            'fresh_media_url' => 'https://af2.dl365s.com/download/joker?start_download=1',
            'download_referer' => 'https://aflaam.com/download/6120/920/joker',
            'user_agent' => 'Playwright test browser',
            'content_length' => 822203346,
            'supports_range' => true,
            'idempotency_key' => 'joker-2019-import-0001',
            'cookie' => 'aflaam-session=scoped',
            'cookie_host' => 'af2.dl365s.com',
        ];
    }

    private function createResolveTask(array $payload, int $attempt = 1): MovieSourceTask
    {
        $owner = User::query()->findOrFail(config('movie_imports.oracle_import_user_id'));

        return MovieSourceTask::query()->create([
            'task_id' => $payload['task_id'],
            'user_id' => $owner->getKey(),
            'operation' => 'resolve',
            'status' => 'running',
            'attempts' => $attempt,
            'lease_expires_at' => now()->addMinutes(5),
            'request_payload' => array_filter([
                'source_url' => $payload['source_url'],
                'existing_import_id' => $payload['existing_import_id'] ?? null,
            ], static fn (mixed $value): bool => $value !== null),
        ]);
    }

    private function endpoint(): string
    {
        return 'https://friends.test/api/internal/oracle/v1/movie-imports';
    }
}
