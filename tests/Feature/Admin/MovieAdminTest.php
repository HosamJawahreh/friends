<?php

namespace Tests\Feature\Admin;

use App\Models\Movie;
use App\Models\MovieImport;
use App\Models\User;
use App\Support\FilmohubSubtitleProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MovieAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_members_receive_403_on_admin_movie_pages(): void
    {
        $member = User::factory()->create(['is_admin' => false]);
        $movie = $this->createMovie();

        $this->actingAs($member)
            ->get(route('admin.library.movies.show', $movie))
            ->assertForbidden();
    }

    public function test_administrator_can_view_edit_and_delete_a_movie(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('movies/private-movie.mp4', '0123456789');
        Storage::disk('local')->put('movies/private-movie.poster.webp', 'poster');
        $admin = User::factory()->create(['is_admin' => true]);
        $streamToken = str_repeat('a', 64);
        $streamPath = 'media/movies/'.$streamToken.'/private-movie.mp4';
        $mirrorDirectory = public_path(dirname($streamPath));
        File::makeDirectory($mirrorDirectory, 0755, true, true);
        File::put(public_path($streamPath), 'public stream copy');
        $movie = $this->createMovie([
            'disk_path' => 'movies/private-movie.mp4',
            'poster_path' => 'movies/private-movie.poster.webp',
            'public_stream_token' => $streamToken,
            'public_stream_path' => $streamPath,
        ]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'movie_id' => $movie->id,
            'title' => $movie->title,
            'source' => 'Filmohub',
            'source_url' => 'https://filmohub.example/movie/private-movie',
            'status' => 'complete',
            'idempotency_key' => 'movie-admin-delete-import-test',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.show', $movie))
            ->assertOk()
            ->assertSee($movie->title)
            ->assertSee(route('movies.stream', $movie), false)
            ->assertSee('MOVIE DETAILS')
            ->assertDontSee(route('admin.library.movies.retry-subtitles', $movie), false)
            ->assertDontSee(route('admin.library.movies.edit', $movie), false)
            ->assertDontSee(route('admin.library.movies.destroy', $movie), false);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.create', ['tab' => 'collection']))
            ->assertOk()
            ->assertSee(route('admin.library.movies.edit', $movie), false)
            ->assertSee(route('admin.library.movies.destroy', $movie), false)
            ->assertSee("return confirm('Delete this movie and keep its private media files?')", false);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.edit', $movie))
            ->assertOk()
            ->assertSee('name="title"', false)
            ->assertSee('name="description"', false)
            ->assertSee('name="poster"', false)
            ->assertSee(route('admin.library.movies.refresh-metadata', $movie), false);

        $this->actingAs($admin)
            ->patch(route('admin.library.movies.update', $movie), [
                'title' => 'Updated Movie',
                'description' => 'Updated description.',
            ])
            ->assertRedirect(route('admin.library.movies.show', $movie))
            ->assertSessionHas('status', 'Movie updated.');

        $this->assertDatabaseHas('movies', [
            'id' => $movie->id,
            'title' => 'Updated Movie',
            'description' => 'Updated description.',
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.library.movies.destroy', $movie))
            ->assertRedirect(route('admin.library.index'))
            ->assertSessionHas('status', 'Movie removed from the library. Private media files were kept.');

        $this->assertDatabaseMissing('movies', ['id' => $movie->id]);
        $this->assertDatabaseMissing('movie_imports', ['id' => $import->id]);
        Storage::disk('local')->assertExists('movies/private-movie.mp4');
        Storage::disk('local')->assertExists('movies/private-movie.poster.webp');
        $this->assertFileDoesNotExist(public_path($streamPath));
        File::deleteDirectory($mirrorDirectory);
    }

    public function test_administrator_can_refresh_a_movies_official_description_and_poster(): void
    {
        Storage::fake('local');
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response(
                $this->catalogEvent().$this->catalogDone(),
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
            'www.filmohub.com/api/img*' => Http::response(
                File::get(public_path('images/hero/central-perk-cafe.webp')),
                200,
                ['Content-Type' => 'image/webp'],
            ),
        ]);
        Http::preventStrayRequests();
        $admin = User::factory()->create(['is_admin' => true]);
        $movie = $this->createMovie([
            'title' => 'Scent of a Woman (1992)',
            'description' => 'Promotional streaming copy.',
            'disk_path' => 'movies/scent-of-a-woman.mp4',
            'source_metadata' => ['year' => 1992],
        ]);

        $this->actingAs($admin)
            ->post(route('admin.library.movies.refresh-metadata', $movie))
            ->assertRedirect(route('admin.library.movies.edit', $movie))
            ->assertSessionHas('status', 'Official movie metadata and poster refreshed.');

        $this->assertDatabaseHas('movies', [
            'id' => $movie->id,
            'description' => 'Official catalog overview.',
            'poster_path' => 'movies/scent-of-a-woman.poster.webp',
        ]);
        $this->assertSame('TMDb', $movie->fresh()->source_metadata['metadata_field_sources']['description']);
        Storage::disk('local')->assertExists('movies/scent-of-a-woman.poster.webp');
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://www.filmohub.com/api/img?p=scent');
    }

    public function test_members_cannot_refresh_movie_metadata(): void
    {
        Http::preventStrayRequests();
        $movie = $this->createMovie();

        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->post(route('admin.library.movies.refresh-metadata', $movie))
            ->assertForbidden();

        $this->assertSame('A private movie.', $movie->fresh()->description);
    }

    public function test_administrator_can_retry_arabic_subtitles_for_a_movie(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('movies/John.Q.mp4', 'movie bytes');
        $admin = User::factory()->create(['is_admin' => true]);
        $movie = $this->createMovie([
            'title' => 'John Q (2002)',
            'disk_path' => 'movies/John.Q.mp4',
            'source_metadata' => [
                'original_title' => 'John Q',
                'year' => 2002,
                'imdb_id' => 'tt0251160',
                'selected_filename' => 'John.Q.2002.1080p.BluRay.mp4',
            ],
        ]);
        $temporarySubtitlePath = 'movies/.subtitle-retries/movie-'.$movie->getKey().'.ar.srt';
        Storage::disk('local')->put($temporarySubtitlePath, "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n");
        $subtitles = \Mockery::mock(FilmohubSubtitleProvider::class);
        $subtitles->shouldReceive('downloadBestMatch')
            ->once()
            ->with(
                'John Q',
                2002,
                'tt0251160',
                null,
                null,
                'movies/.subtitle-retries/movie-'.$movie->getKey(),
                'John.Q.2002.1080p.BluRay.mp4',
                true,
            )
            ->andReturn([
                'path' => $temporarySubtitlePath,
                'status' => 'attached',
                'metadata' => ['provider' => 'Subf2m', 'release' => 'John Q 720p BluRay'],
            ]);
        $this->app->instance(FilmohubSubtitleProvider::class, $subtitles);

        $this->actingAs($admin)
            ->from(route('admin.library.movies.show', $movie))
            ->post(route('admin.library.movies.retry-subtitles', $movie))
            ->assertRedirect(route('admin.library.movies.show', $movie))
            ->assertSessionHas('status', 'Arabic subtitles added to the movie.');

        $movie->refresh();
        $this->assertSame('movies/John.Q.ar.srt', $movie->subtitle_path);
        $this->assertSame('ar', $movie->subtitle_language);
        $this->assertSame('attached', $movie->source_metadata['subtitle_status']);
        $this->assertSame('Subf2m', $movie->source_metadata['subtitle_metadata']['provider']);
        Storage::disk('local')->assertExists($movie->subtitle_path);
        Storage::disk('local')->assertMissing($temporarySubtitlePath);
    }

    public function test_movie_subtitle_retry_reports_no_match_without_changing_the_media(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('movies/private-movie.mp4', 'movie bytes');
        $admin = User::factory()->create(['is_admin' => true]);
        $movie = $this->createMovie();
        $subtitles = \Mockery::mock(FilmohubSubtitleProvider::class);
        $subtitles->shouldReceive('downloadBestMatch')
            ->once()
            ->andReturn(['path' => null, 'status' => 'no_match']);
        $this->app->instance(FilmohubSubtitleProvider::class, $subtitles);

        $this->actingAs($admin)
            ->from(route('admin.library.movies.show', $movie))
            ->post(route('admin.library.movies.retry-subtitles', $movie))
            ->assertRedirect(route('admin.library.movies.show', $movie))
            ->assertSessionHasErrors([
                'subtitle' => 'No Arabic subtitle matched this movie on SubSource or SubDL.',
            ]);

        $movie->refresh();
        $this->assertNull($movie->subtitle_path);
        $this->assertSame('no_match', $movie->source_metadata['subtitle_status']);
        Storage::disk('local')->assertExists($movie->disk_path);
    }

    public function test_movie_subtitle_retry_reports_provider_outages_without_changing_the_movie(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('movies/private-movie.mp4', 'movie bytes');
        $admin = User::factory()->create(['is_admin' => true]);
        $movie = $this->createMovie();
        $subtitles = \Mockery::mock(FilmohubSubtitleProvider::class);
        $subtitles->shouldReceive('downloadBestMatch')
            ->once()
            ->andReturn(['path' => null, 'status' => 'unavailable']);
        $this->app->instance(FilmohubSubtitleProvider::class, $subtitles);

        $this->actingAs($admin)
            ->from(route('admin.library.movies.show', $movie))
            ->post(route('admin.library.movies.retry-subtitles', $movie))
            ->assertRedirect(route('admin.library.movies.show', $movie))
            ->assertSessionHasErrors([
                'subtitle' => 'Subtitle providers are temporarily unavailable. The movie file is unchanged; please retry later.',
            ]);

        $this->assertNull($movie->fresh()->subtitle_path);
        Storage::disk('local')->assertExists($movie->disk_path);
    }

    public function test_movie_subtitle_retry_reports_when_the_movie_file_is_missing(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $movie = $this->createMovie();
        $subtitles = \Mockery::mock(FilmohubSubtitleProvider::class);
        $subtitles->shouldNotReceive('downloadBestMatch');
        $this->app->instance(FilmohubSubtitleProvider::class, $subtitles);

        $this->actingAs($admin)
            ->from(route('admin.library.movies.show', $movie))
            ->post(route('admin.library.movies.retry-subtitles', $movie))
            ->assertRedirect(route('admin.library.movies.show', $movie))
            ->assertSessionHasErrors([
                'subtitle' => 'The movie file is missing from private storage, so subtitle search could not run.',
            ]);

        $this->assertNull($movie->fresh()->subtitle_path);
    }

    public function test_members_cannot_retry_movie_subtitles(): void
    {
        Storage::fake('local');
        $movie = $this->createMovie();
        $subtitles = \Mockery::mock(FilmohubSubtitleProvider::class);
        $subtitles->shouldNotReceive('downloadBestMatch');
        $this->app->instance(FilmohubSubtitleProvider::class, $subtitles);

        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->post(route('admin.library.movies.retry-subtitles', $movie))
            ->assertForbidden();

        $this->assertNull($movie->fresh()->subtitle_path);
    }

    private function catalogEvent(): string
    {
        return 'event: result'.PHP_EOL
            .'data: '.json_encode([
                'title' => [
                    'title' => 'Scent of a Woman',
                    'mediaType' => 'movie',
                    'releaseYear' => 1992,
                    'tmdbId' => 9475,
                    'overview' => 'Official catalog overview.',
                    'posterUrl' => '/api/img?p=scent',
                ],
                'source' => 'catalog',
            ], JSON_THROW_ON_ERROR).PHP_EOL.PHP_EOL;
    }

    private function catalogDone(): string
    {
        return 'event: done'.PHP_EOL.'data: {"total":1}'.PHP_EOL.PHP_EOL;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createMovie(array $attributes = []): Movie
    {
        return Movie::query()->create([
            'title' => 'Private Movie',
            'description' => 'A private movie.',
            'filename' => 'private-movie.mp4',
            'disk_path' => 'movies/private-movie.mp4',
            'poster_path' => null,
            'file_size_bytes' => 10,
            'is_available' => true,
            ...$attributes,
        ]);
    }
}
