<?php

namespace Tests\Feature\Admin;

use App\Models\Movie;
use App\Models\User;
use App\Support\EpisodePosterGenerator;
use App\Support\Mp4EmbeddedCoverExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class MovieUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_upload_page_redirects_to_login(): void
    {
        $this->get(route('admin.movies.index'))
            ->assertRedirect(route('login'));
    }

    public function test_members_receive_403_when_opening_the_movie_upload_manager(): void
    {
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->get(route('admin.movies.index'))
            ->assertForbidden();
    }

    public function test_members_receive_403_when_uploading_a_movie(): void
    {
        Storage::fake('local');
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->post(route('admin.movies.store'), [
                'movie' => UploadedFile::fake()->create('The.Matrix.1999.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_administrators_can_open_the_upload_manager_with_title_and_description_fields(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.movies.index'))
            ->assertOk()
            ->assertSee('Add a title and description for each movie')
            ->assertSee('accept=".mp4,video/mp4"', false)
            ->assertSee('Add Movies');
    }

    public function test_administrators_can_upload_movies_with_a_title_description_and_generated_cover(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->once()
            ->with('ffmpeg')
            ->andReturn('/fake/ffmpeg');
        $this->mock(EpisodePosterGenerator::class)
            ->shouldReceive('generate')
            ->once()
            ->andReturnUsing(static function (string $binary, string $videoPath, string $posterPath): ?string {
                if ($binary !== '/fake/ffmpeg' || ! is_file($videoPath)) {
                    return 'The upload was not available to the cover generator.';
                }

                file_put_contents($posterPath, 'generated cover');

                return null;
            });

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'title' => 'The Matrix',
                'description' => 'A computer hacker learns the world is not what it seems.',
                'movie' => UploadedFile::fake()
                    ->create('The.Matrix.1999.1080p.WEB-DL.mp4', 1, 'video/mp4')
                    ->size(500_000),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('movie.title', 'The Matrix')
            ->assertJsonPath('poster_ready', true)
            ->assertJsonPath('warning', null);

        $movie = Movie::query()->sole();
        $this->assertModelExists($movie);
        $this->assertSame('The Matrix', $movie->title);
        $this->assertSame('A computer hacker learns the world is not what it seems.', $movie->description);
        $this->assertSame('The.Matrix.1999.1080p.WEB-DL.mp4', $movie->filename);
        Storage::disk('local')->assertExists([
            $movie->disk_path,
            $movie->poster_path,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.movies.index'))
            ->assertOk()
            ->assertSee($movie->title)
            ->assertSee($movie->description);
    }

    public function test_administrators_can_upload_a_movie_with_its_embedded_cover_without_ffmpeg(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $cover = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l0cAAAAASUVORK5CYII=', true);

        $this->mock(Mp4EmbeddedCoverExtractor::class)
            ->shouldReceive('extract')
            ->once()
            ->andReturn(['extension' => 'png', 'contents' => $cover]);
        $this->mock(ExecutableFinder::class)->shouldNotReceive('find');
        $this->mock(EpisodePosterGenerator::class)->shouldNotReceive('generate');

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'title' => 'The Matrix',
                'description' => 'A computer hacker learns the world is not what it seems.',
                'movie' => UploadedFile::fake()->create('The.Matrix.1999.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('poster_ready', true)
            ->assertJsonPath('warning', null);

        $movie = Movie::query()->sole();
        self::assertSame('png', pathinfo($movie->poster_path, PATHINFO_EXTENSION));
        self::assertSame($cover, Storage::disk('local')->get($movie->poster_path));

        $this->get(route('movies.poster', $movie))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
    }

    public function test_movies_are_still_uploaded_when_ffmpeg_is_unavailable(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->once()
            ->with('ffmpeg')
            ->andReturn(null);

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'title' => 'The Matrix',
                'description' => 'A computer hacker learns the world is not what it seems.',
                'movie' => UploadedFile::fake()->create('The.Matrix.1999.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('movie.title', 'The Matrix')
            ->assertJsonPath('poster_ready', false)
            ->assertJsonPath('warning', 'The movie was uploaded, but no usable cover could be extracted or generated. Check the MP4 cover art and FFmpeg availability.');

        $movie = Movie::query()->sole();
        $this->assertNull($movie->poster_path);
        Storage::disk('local')->assertExists($movie->disk_path);
    }

    public function test_uploads_reject_non_mp4_content_with_a_clear_validation_error(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'title' => 'The Matrix',
                'description' => 'A computer hacker learns the world is not what it seems.',
                'movie' => UploadedFile::fake()->create('The.Matrix.mp4', 1, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'movie' => 'Only valid MP4 video content can be uploaded.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_uploads_reject_non_mp4_filenames_even_when_the_content_is_video(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'title' => 'The Matrix',
                'description' => 'A computer hacker learns the world is not what it seems.',
                'movie' => UploadedFile::fake()->create('The.Matrix.mov', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'movie' => 'Movie filenames must use the .mp4 extension.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_uploads_reject_movies_larger_than_two_gigabytes(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'title' => 'The Matrix',
                'description' => 'A computer hacker learns the world is not what it seems.',
                'movie' => UploadedFile::fake()
                    ->create('The.Matrix.mp4', 1, 'video/mp4')
                    ->size(2_097_153),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'movie' => 'Each movie must be 2 GB or smaller.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_uploads_require_a_title_and_description_before_storing_the_movie(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'movie' => UploadedFile::fake()->create('The.Matrix.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'title' => 'Enter a movie title.',
                'description' => 'Add a description for this movie.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_uploads_reject_titles_and_descriptions_over_their_limits(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.movies.store'), [
                'title' => str_repeat('T', 256),
                'description' => str_repeat('D', 2001),
                'movie' => UploadedFile::fake()->create('The.Matrix.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'title' => 'Movie titles must be 255 characters or fewer.',
                'description' => 'Movie descriptions must be 2,000 characters or fewer.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }
}
