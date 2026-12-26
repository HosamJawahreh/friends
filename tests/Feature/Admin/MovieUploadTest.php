<?php

namespace Tests\Feature\Admin;

use App\Models\Movie;
use App\Models\User;
use App\Support\BrowserMoviePreparer;
use App\Support\WebpImageValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class MovieUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_upload_page_redirects_to_login(): void
    {
        $this->get(route('admin.library.index'))
            ->assertRedirect(route('login'));
    }

    public function test_members_receive_403_when_opening_the_movie_upload_manager(): void
    {
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->get(route('admin.library.index'))
            ->assertForbidden();
    }

    public function test_members_receive_403_when_uploading_a_movie(): void
    {
        Storage::fake('local');
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->post(route('admin.library.movies.store'), [
                'movie' => UploadedFile::fake()->create('The.Matrix.1999.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_members_receive_403_when_preparing_a_movie(): void
    {
        Storage::fake('local');
        $member = User::factory()->create(['is_admin' => false]);
        $movie = Movie::query()->create([
            'title' => 'Private Movie',
            'description' => 'A test movie.',
            'filename' => 'private-movie.mp4',
            'disk_path' => 'movies/private-movie.mp4',
            'file_size_bytes' => 100,
            'is_available' => true,
        ]);

        $this->actingAs($member)
            ->post(route('admin.library.movies.prepare', $movie))
            ->assertForbidden();
    }

    public function test_administrators_get_a_clear_message_when_a_movie_file_is_missing(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $movie = Movie::query()->create([
            'title' => 'Missing Movie',
            'description' => 'A missing test movie.',
            'filename' => 'missing-movie.mp4',
            'disk_path' => 'movies/missing-movie.mp4',
            'file_size_bytes' => 100,
            'is_available' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.library.index'))
            ->post(route('admin.library.movies.prepare', $movie))
            ->assertRedirect(route('admin.library.index'))
            ->assertSessionHas('status', 'The private movie file is missing.');
    }

    public function test_administrators_prepare_a_private_movie_without_publishing_it(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('movies/private-movie.mp4', 'sample movie bytes');
        $admin = User::factory()->create(['is_admin' => true]);
        $movie = Movie::query()->create([
            'title' => 'Private Movie',
            'description' => 'A test movie.',
            'filename' => 'private-movie.mp4',
            'disk_path' => 'movies/private-movie.mp4',
            'file_size_bytes' => 1,
            'is_available' => true,
        ]);
        $absolutePath = Storage::disk('local')->path($movie->disk_path);
        $this->mock(BrowserMoviePreparer::class)
            ->shouldReceive('prepare')
            ->once()
            ->with($absolutePath)
            ->andReturn([
                'prepared' => true,
                'video_codec' => 'h264',
                'audio_codec' => 'aac',
                'message' => 'The movie was converted and is ready for browser playback.',
            ]);

        $this->actingAs($admin)
            ->post(route('admin.library.movies.prepare', $movie))
            ->assertRedirect(route('admin.library.index'))
            ->assertSessionHas('status', 'The movie was converted and is ready for browser playback.');

        $movie->refresh();
        self::assertSame(strlen('sample movie bytes'), $movie->file_size_bytes);
        self::assertNull($movie->public_stream_path);
    }

    public function test_administrators_can_publish_a_random_browser_stream_mirror(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('movies/private-movie.mp4', '0123456789');
        $movie = Movie::query()->create([
            'title' => 'Private Movie',
            'description' => 'A browser-stream test.',
            'filename' => 'private-movie.mp4',
            'disk_path' => 'movies/private-movie.mp4',
            'file_size_bytes' => 10,
            'is_available' => true,
        ]);

        $absolutePath = Storage::disk('local')->path($movie->disk_path);
        $result = app(BrowserMoviePreparer::class)->publish($movie, $absolutePath);

        try {
            self::assertTrue($result['published']);
            self::assertSame(64, mb_strlen((string) $movie->public_stream_token));
            self::assertSame($result['path'], $movie->public_stream_path);
            self::assertFileExists(public_path($result['path']));
            self::assertSame('0123456789', file_get_contents(public_path($result['path'])));
        } finally {
            if ($movie->public_stream_token !== null) {
                File::deleteDirectory(public_path('media/movies/'.$movie->public_stream_token));
            }
        }
    }

    public function test_administrators_can_open_the_movie_upload_page(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.create'))
            ->assertOk()
            ->assertSee('Enter a title and description, choose an optional poster, then upload one MP4')
            ->assertSee('accept=".mp4,video/mp4"', false)
            ->assertSee('name="title"', false)
            ->assertSee('name="description"', false)
            ->assertSee('name="poster"', false)
            ->assertSee('name="movie"', false)
            ->assertSee('data-upload-chunk-size="4194304"', false)
            ->assertSee('select the same file again to resume')
            ->assertSee('Library Studio')
            ->assertDontSee('Friends Episodes')
            ->assertDontSee('Add Movies');
    }

    public function test_library_studio_links_to_separate_movie_and_series_pages(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.library.index'))
            ->assertOk()
            ->assertSee(route('admin.library.movies.create'), false)
            ->assertSee(route('admin.library.series.create'), false)
            ->assertSee('Add a movie')
            ->assertSee('Add a series')
            ->assertSee('Active imports')
            ->assertSee('Import activity')
            ->assertSee('Manage people')
            ->assertSee('Accounts')
            ->assertSee('System')
            ->assertSee('admin-sidebar-nav', false)
            ->assertDontSee('name="movie"', false)
            ->assertDontSee('name="season_count"', false);
    }

    public function test_administrators_can_upload_a_movie_from_the_browser_form(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->once()
            ->with('ffmpeg')
            ->andReturn(null);

        $this->actingAs($admin)
            ->post(route('admin.library.movies.store'), [
                'title' => 'The Matrix',
                'description' => 'A computer hacker learns the world is not what it seems.',
                'movie' => UploadedFile::fake()->create('The.Matrix.1999.mp4', 1, 'video/mp4'),
            ])
            ->assertRedirect(route('admin.library.movies.create', ['tab' => 'upload']))
            ->assertSessionHas('status', 'Movie uploaded successfully.');

        $movie = Movie::query()->sole();
        $this->assertSame('The Matrix', $movie->title);
        $this->assertSame('A computer hacker learns the world is not what it seems.', $movie->description);
        $this->assertNull($movie->public_stream_path);
        Storage::disk('local')->assertExists($movie->disk_path);
    }

    public function test_browser_movie_upload_requires_a_title_and_description(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->from(route('admin.library.movies.create'))
            ->post(route('admin.library.movies.store'), [
                'movie' => UploadedFile::fake()->create('The.Matrix.1999.mp4', 1, 'video/mp4'),
            ])
            ->assertRedirect(route('admin.library.movies.create'))
            ->assertSessionHasErrors(['title', 'description']);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_administrators_get_a_branded_poster_when_ffmpeg_is_unavailable(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        config(['movie_imports.cdp_url' => 'http://127.0.0.1:9222']);

        $finder = $this->mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('ffmpeg')->andReturn(null);
        $finder->shouldReceive('find')->with('node')->andReturn(null);
        $finder->shouldReceive('find')->with('ffprobe')->andReturn(null);

        $this->actingAs($admin)
            ->post(route('admin.library.movies.store'), [
                'title' => 'The Matrix',
                'description' => 'A computer hacker learns the world is not what it seems.',
                'movie' => UploadedFile::fake()
                    ->create('The.Matrix.1999.1080p.WEB-DL.mp4', 1, 'video/mp4')
                    ->size(500_000),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('movie.title', 'The Matrix')
            ->assertJsonPath('poster_ready', true)
            ->assertJsonPath('poster_source', 'branded')
            ->assertJsonPath('warning', null);

        $movie = Movie::query()->sole();
        $this->assertModelExists($movie);
        $this->assertSame('The Matrix', $movie->title);
        $this->assertSame('A computer hacker learns the world is not what it seems.', $movie->description);
        $this->assertSame('The.Matrix.1999.1080p.WEB-DL.mp4', $movie->filename);
        Storage::disk('local')->assertExists($movie->disk_path);
        self::assertSame(
            pathinfo($movie->disk_path, PATHINFO_DIRNAME).'/'.pathinfo($movie->disk_path, PATHINFO_FILENAME).'.poster.webp',
            $movie->poster_path,
        );
        $poster = Storage::disk('local')->get($movie->poster_path);
        self::assertTrue(WebpImageValidator::isValidContents($poster));

        $this->actingAs($admin)
            ->get(route('admin.library.movies.create'))
            ->assertOk()
            ->assertSee($movie->title)
            ->assertSee($movie->description);
    }

    public function test_administrators_can_upload_a_private_movie_poster(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $poster = UploadedFile::fake()->image('cover.jpg', 600, 900);
        $this->mock(ExecutableFinder::class)
            ->shouldNotReceive('find');

        $this->actingAs($admin)
            ->post(route('admin.library.movies.store'), [
                'title' => 'The Sample Movie',
                'description' => 'A private movie with custom artwork.',
                'poster' => $poster,
                'movie' => UploadedFile::fake()->create('sample-movie.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('movie.title', 'The Sample Movie')
            ->assertJsonPath('poster_ready', true)
            ->assertJsonPath('poster_source', 'existing');

        $movie = Movie::query()->sole();
        $this->assertSame('A private movie with custom artwork.', $movie->description);
        Storage::disk('local')->assertExists($movie->poster_path);
        $posterContents = Storage::disk('local')->get($movie->poster_path);
        self::assertTrue(WebpImageValidator::isValidContents($posterContents));
        $imageInfo = getimagesizefromstring($posterContents);
        self::assertIsArray($imageInfo);
        self::assertSame(600, $imageInfo[0]);
        self::assertSame(900, $imageInfo[1]);
    }

    public function test_movie_upload_rejects_an_invalid_poster_before_storing_the_movie(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.library.movies.store'), [
                'title' => 'The Sample Movie',
                'description' => 'A movie description.',
                'poster' => UploadedFile::fake()->create('cover.jpg', 1, 'application/pdf'),
                'movie' => UploadedFile::fake()->create('sample-movie.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'poster' => 'Choose a valid image for the movie poster.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('movies', 0);
    }

    public function test_uploads_reject_non_mp4_content_with_a_clear_validation_error(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.library.movies.store'), [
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
            ->post(route('admin.library.movies.store'), [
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
            ->post(route('admin.library.movies.store'), [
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
            ->post(route('admin.library.movies.store'), [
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
            ->post(route('admin.library.movies.store'), [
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

    public function test_administrators_cannot_open_the_removed_upload_pages(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get('/manage/uploads')
            ->assertNotFound();

        $this->get('/manage/movies')->assertNotFound();
    }
}
