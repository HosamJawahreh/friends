<?php

namespace Tests\Feature\Admin;

use App\Models\Movie;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class MovieUploadSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_users_cannot_start_movie_uploads(): void
    {
        $this->postJson(route('admin.library.movies.uploads.store'), $this->sessionPayload())
            ->assertUnauthorized();
    }

    public function test_non_admin_members_cannot_start_movie_uploads(): void
    {
        Storage::fake('local');
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->postJson(route('admin.library.movies.uploads.store'), $this->sessionPayload())
            ->assertForbidden();

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_administrators_can_append_ordered_chunks_and_resume_from_the_saved_offset(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $bytes = $this->mp4Bytes();
        $uploadId = '93b1a932-8343-4f3e-a355-1bcfa1736f31';

        $this->actingAs($admin)
            ->postJson(route('admin.library.movies.uploads.store'), $this->sessionPayload($uploadId, strlen($bytes)))
            ->assertOk()
            ->assertJsonPath('offset', 0)
            ->assertJsonPath('status', 'uploading');

        $firstChunk = substr($bytes, 0, 40);
        $this->post(route('admin.library.movies.uploads.update', $uploadId), [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $firstChunk),
        ], [
            'Accept' => 'application/json',
            'Content-Range' => 'bytes 1-40/'.strlen($bytes),
        ])->assertConflict()->assertJsonPath('offset', 0);

        $this->post(route('admin.library.movies.uploads.update', $uploadId), [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $firstChunk),
        ], [
            'Accept' => 'application/json',
            'Content-Range' => 'bytes 0-39/'.strlen($bytes),
        ])->assertOk()->assertJsonPath('offset', 40);

        $this->post(route('admin.library.movies.uploads.update', $uploadId), [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $firstChunk),
        ], [
            'Accept' => 'application/json',
            'Content-Range' => 'bytes 0-39/'.strlen($bytes),
        ])->assertConflict()->assertJsonPath('offset', 40);

        $this->getJson(route('admin.library.movies.uploads.show', $uploadId))
            ->assertOk()
            ->assertJsonPath('offset', 40)
            ->assertJsonPath('title', 'The Sample Movie');

        $this->post(route('admin.library.movies.uploads.update', $uploadId), [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', substr($bytes, 40)),
        ], [
            'Accept' => 'application/json',
            'Content-Range' => 'bytes 40-'.(strlen($bytes) - 1).'/'.strlen($bytes),
        ])->assertOk()->assertJsonPath('offset', strlen($bytes));
    }

    public function test_movie_upload_sessions_are_private_to_the_administrator_who_started_them(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $otherAdmin = User::factory()->create(['is_admin' => true]);
        $uploadId = 'f7f0d182-8de1-4fbb-910a-eaf849fbcae1';

        $this->actingAs($admin)
            ->postJson(route('admin.library.movies.uploads.store'), $this->sessionPayload($uploadId))
            ->assertOk();

        $this->actingAs($otherAdmin)
            ->getJson(route('admin.library.movies.uploads.show', $uploadId))
            ->assertForbidden();
    }

    public function test_incomplete_movie_uploads_cannot_be_finalized(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $uploadId = 'b7f7b38b-4410-4b54-a717-a4f5c376f8cc';

        $this->actingAs($admin)
            ->postJson(route('admin.library.movies.uploads.store'), $this->sessionPayload($uploadId))
            ->assertOk();

        $this->postJson(route('admin.library.movies.uploads.complete', $uploadId))
            ->assertConflict()
            ->assertJsonPath('message', 'The movie upload is incomplete.')
            ->assertJsonPath('offset', 0);

        $this->assertDatabaseCount('movies', 0);
    }

    public function test_non_mp4_content_cannot_be_finalized_as_a_movie(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $uploadId = 'c188ddcc-8702-484f-9f2c-b559388fb728';
        $bytes = 'This is not MP4 content.';

        $this->actingAs($admin)
            ->postJson(route('admin.library.movies.uploads.store'), $this->sessionPayload($uploadId, strlen($bytes)))
            ->assertOk();

        $this->post(route('admin.library.movies.uploads.update', $uploadId), [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $bytes),
        ], [
            'Accept' => 'application/json',
            'Content-Range' => 'bytes 0-'.(strlen($bytes) - 1).'/'.strlen($bytes),
        ])->assertOk();

        $this->postJson(route('admin.library.movies.uploads.complete', $uploadId))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The uploaded file is not a valid MP4 movie.');

        $this->assertDatabaseCount('movies', 0);
    }

    public function test_completed_uploads_create_one_movie_and_are_safe_to_finalize_again(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->once()
            ->with('ffmpeg')
            ->andReturn(null);

        $bytes = $this->mp4Bytes();
        $uploadId = 'd90cf4a9-2118-4f9d-b302-f50bc7de55b7';

        $this->actingAs($admin)
            ->postJson(route('admin.library.movies.uploads.store'), $this->sessionPayload($uploadId, strlen($bytes)))
            ->assertOk();

        $this->post(route('admin.library.movies.uploads.update', $uploadId), [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $bytes),
        ], [
            'Accept' => 'application/json',
            'Content-Range' => 'bytes 0-'.(strlen($bytes) - 1).'/'.strlen($bytes),
        ])->assertOk()->assertJsonPath('offset', strlen($bytes));

        $this->postJson(route('admin.library.movies.uploads.complete', $uploadId))
            ->assertCreated()
            ->assertJsonPath('message', 'Movie uploaded.')
            ->assertJsonPath('movie.title', 'The Sample Movie');

        $movie = Movie::query()->sole();
        $this->assertSame($uploadId, $movie->upload_id);
        $this->assertSame('The Sample Movie', $movie->title);
        $this->assertSame('A resumable private movie upload.', $movie->description);
        $this->assertNull($movie->public_stream_path);
        Storage::disk('local')->assertExists($movie->disk_path);

        $this->postJson(route('admin.library.movies.uploads.complete', $uploadId))
            ->assertOk()
            ->assertJsonPath('movie.id', $movie->id);

        $this->assertDatabaseCount('movies', 1);
        $this->getJson(route('admin.library.movies.uploads.show', $uploadId))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-cache, private')
            ->assertJsonPath('status', 'complete')
            ->assertJsonPath('result.movie.id', $movie->id);
    }

    public function test_finalization_recovers_when_the_movie_was_moved_before_confirmation(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->once()
            ->with('ffmpeg')
            ->andReturn(null);

        $bytes = $this->mp4Bytes();
        $uploadId = 'c86a3dab-f329-4eb6-9234-f812ef397774';

        $this->actingAs($admin)
            ->postJson(route('admin.library.movies.uploads.store'), $this->sessionPayload($uploadId, strlen($bytes)))
            ->assertOk();

        $this->post(route('admin.library.movies.uploads.update', $uploadId), [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $bytes),
        ], [
            'Accept' => 'application/json',
            'Content-Range' => 'bytes 0-'.(strlen($bytes) - 1).'/'.strlen($bytes),
        ])->assertOk();

        $stagedPath = "tmp/movie-uploads/{$admin->id}/{$uploadId}/movie.part";
        $storedPath = "movies/{$admin->id}/{$uploadId}.mp4";
        self::assertTrue(Storage::disk('local')->move($stagedPath, $storedPath));

        $this->postJson(route('admin.library.movies.uploads.complete', $uploadId))
            ->assertCreated()
            ->assertJsonPath('movie.title', 'The Sample Movie');

        $this->assertDatabaseCount('movies', 1);
        $this->getJson(route('admin.library.movies.uploads.show', $uploadId))
            ->assertJsonPath('offset', strlen($bytes))
            ->assertJsonPath('status', 'complete');
    }

    private function sessionPayload(
        string $uploadId = '93b1a932-8343-4f3e-a355-1bcfa1736f31',
        int $fileSize = 100,
    ): array {
        return [
            'upload_id' => $uploadId,
            'title' => 'The Sample Movie',
            'description' => 'A resumable private movie upload.',
            'filename' => 'sample-movie.mp4',
            'file_size_bytes' => $fileSize,
            'file_last_modified' => 1_700_000_000_000,
        ];
    }

    private function mp4Bytes(): string
    {
        return "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2avc1mp41".str_repeat("\x00", 128);
    }
}
