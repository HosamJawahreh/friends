<?php

namespace Tests\Feature;

use App\Jobs\ImportMovie;
use App\Models\MovieImport;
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

    public function test_authenticated_https_payload_creates_one_existing_import_job_without_persisting_temporary_media_url(): void
    {
        Queue::fake();
        $payload = $this->payload();

        $response = $this->withToken($this->token)->postJson($this->endpoint(), $payload);

        $response->assertAccepted()
            ->assertJsonPath('accepted', true)
            ->assertJsonPath('queue_status', 'queued')
            ->assertJsonPath('duplicate', false);
        $this->assertDatabaseHas('movie_imports', [
            'title' => 'Joker (2019)',
            'source' => 'Aflaam',
            'idempotency_key' => $payload['idempotency_key'],
        ]);
        $import = MovieImport::query()->firstOrFail();
        $metadata = json_encode($import->source_metadata, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($payload['media_url'], $metadata);
        $this->assertStringNotContainsString($payload['cookie'], $metadata);
        $this->assertSame(['Crime', 'Drama'], $import->source_metadata['genres']);
        $this->assertSame(['Todd Phillips'], $import->source_metadata['director']);
        $this->assertSame(['Joaquin Phoenix'], $import->source_metadata['cast']);
        $this->assertSame('en', $import->source_metadata['original_language']);
        $this->assertSame('Joker.2019.720p.BluRay.aflaam.com.mp4', $import->source_metadata['selected_filename']);
        $this->assertSame('af2.dl365s.com', $import->source_metadata['selected_server']);
        $this->assertSame(['Aflaam', 'TopCinema'], $import->source_metadata['metadata_providers']);
        Queue::assertPushed(ImportMovie::class, fn (ImportMovie $job): bool => $job->importId === $import->getKey()
            && $job->resolvedVariant['url'] === $payload['media_url']
            && $job->resolvedVariant['quality'] === '720p'
            && $job->resolvedVariant['server'] === 'af2.dl365s.com'
            && $job->resolvedVariant['filename'] === 'Joker.2019.720p.BluRay.aflaam.com.mp4'
            && $job->resolvedVariant['referer'] === $payload['download_referer']
            && $job->resolvedVariant['user_agent'] === $payload['user_agent']
            && $job->resolvedVariant['cookie_host'] === 'af2.dl365s.com'
            && $job->resolvedVariant['supports_range'] === true
        );
    }

    public function test_same_idempotency_key_returns_the_existing_import_without_dispatching_a_duplicate(): void
    {
        Queue::fake();
        $payload = $this->payload();
        $first = $this->withToken($this->token)->postJson($this->endpoint(), $payload)->assertAccepted();
        $second = $this->withToken($this->token)->postJson($this->endpoint(), $payload)
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->assertSame($first->json('import_id'), $second->json('import_id'));
        $this->assertDatabaseCount('movie_imports', 1);
        Queue::assertPushed(ImportMovie::class, 1);
    }

    public function test_missing_or_invalid_bearer_token_is_rejected(): void
    {
        $this->postJson($this->endpoint(), $this->payload())->assertUnauthorized();
        $this->withToken('invalid-token')->postJson($this->endpoint(), $this->payload())->assertUnauthorized();
        $this->assertDatabaseCount('movie_imports', 0);
    }

    public function test_insecure_http_is_rejected_before_payload_processing(): void
    {
        $this->call('POST', '/api/internal/oracle/v1/movie-imports', $this->payload(), [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'CONTENT_TYPE' => 'application/json',
        ])->assertBadRequest();
    }

    public function test_unapproved_media_host_and_wrong_cookie_scope_are_rejected(): void
    {
        $payload = $this->payload();
        $payload['media_url'] = 'https://127.0.0.1/private.mp4';
        $this->withToken($this->token)->postJson($this->endpoint(), $payload)->assertUnprocessable();

        $payload = $this->payload();
        $payload['cookie_host'] = 'aflaam.com';
        $this->withToken($this->token)->postJson($this->endpoint(), $payload)->assertUnprocessable();
        $this->assertDatabaseCount('movie_imports', 0);
    }

    public function test_filename_paths_are_rejected(): void
    {
        $payload = $this->payload();
        $payload['filename'] = '../Joker.mp4';

        $this->withToken($this->token)->postJson($this->endpoint(), $payload)->assertUnprocessable();
        $this->assertDatabaseCount('movie_imports', 0);
    }

    public function test_unconfigured_owner_returns_service_unavailable(): void
    {
        config(['movie_imports.oracle_import_user_id' => null]);

        $this->withToken($this->token)->postJson($this->endpoint(), $this->payload())->assertServiceUnavailable();
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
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
            'subtitle_language' => 'ar',
            'quality' => '720p',
            'server' => 'af2.dl365s.com',
            'filename' => 'Joker.2019.720p.BluRay.aflaam.com.mp4',
            'media_url' => 'https://af2.dl365s.com/download/joker?start_download=1',
            'download_referer' => 'https://aflaam.com/download/6120/920/joker',
            'user_agent' => 'Playwright test browser',
            'content_length' => 822203346,
            'supports_range' => true,
            'idempotency_key' => 'joker-2019-import-0001',
            'metadata_providers' => ['Aflaam', 'TopCinema'],
            'metadata_provenance' => ['director' => ['TopCinema']],
            'fallback_sources' => ['TopCinema' => 'https://web6.topcinema.fan/joker-2019/'],
            'cookie' => 'aflaam-session=scoped',
            'cookie_host' => 'af2.dl365s.com',
        ];
    }

    private function endpoint(): string
    {
        return 'https://friends.test/api/internal/oracle/v1/movie-imports';
    }
}
