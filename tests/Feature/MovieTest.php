<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\MovieWatchProgress;
use App\Models\Series;
use App\Models\User;
use App\Support\MediaSubtitleInspector;
use App\Support\MovieSourceAggregator;
use App\Support\PrivateMediaLibrary;
use App\Support\SubtitleAwareMediaDownload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MovieTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_movie_catalog_requires_authentication(): void
    {
        $this->get(route('home'))
            ->assertRedirect(route('login'));
    }

    public function test_the_friends_library_uses_its_new_url_and_heading(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee('class="movies-heading"', false)
            ->assertSee('class="home-cover-image"', false)
            ->assertSee(asset('images/hero/friends-central-perk-cover.jpeg'), false)
            ->assertSee('class="home-cover-welcome"', false)
            ->assertSee('class="home-feature-strip"', false)
            ->assertDontSee('home-feature-icon', false)
            ->assertSee('Subtitles in Multiple Languages')
            ->assertSee('Continue Watching Anytime')
            ->assertSee('Download to Your Library or Device')
            ->assertDontSee('Watch or download with your preferred subtitles.')
            ->assertSee('fetchpriority="high"', false)
            ->assertSee('<h2 class="sr-only" id="movie-library-heading">Friends Library</h2>', false)
            ->assertSee('href="'.url('/').'"', false);

        $this->get('/movies')->assertRedirect(route('home'));
    }

    public function test_home_shows_a_compact_continue_watching_item_for_the_latest_movie(): void
    {
        $this->travelTo('2026-12-24 12:00:00');
        $user = User::factory()->create();
        $episode = $this->createEpisode();
        $user->watchProgress()->create([
            'episode_id' => $episode->id,
            'position_seconds' => 20,
            'duration_seconds' => 100,
        ]);

        $this->travel(1)->seconds();
        $movie = $this->createMovie('A Family Favorite', 'A.Family.Favorite.mp4');
        $this->createProgress($user, $movie, 300, 600);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('class="home-cover"', false)
            ->assertSee('class="home-continue-strip"', false)
            ->assertSee('class="home-continue-action" href="'.route('movies.show', $movie).'">Continue Watching', false)
            ->assertSee($movie->title)
            ->assertSee('style="width: 50%"', false)
            ->assertSee(route('movies.show', $movie), false)
            ->assertDontSee('class="movies-heading"', false);
    }

    public function test_home_resumes_the_latest_episode_over_an_older_movie(): void
    {
        $this->travelTo('2026-12-24 12:00:00');
        $user = User::factory()->create();
        $movie = $this->createMovie('An Older Movie', 'An.Older.Movie.mp4');
        $this->createProgress($user, $movie, 40, 120);

        $this->travel(1)->seconds();
        $episode = $this->createEpisode('The Latest Episode');
        $user->watchProgress()->create([
            'episode_id' => $episode->id,
            'position_seconds' => 35,
            'duration_seconds' => 100,
        ]);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('class="home-continue-strip"', false)
            ->assertSee($episode->title)
            ->assertSee('Family Series · S01E01')
            ->assertSee('style="width: 35%"', false)
            ->assertSee(route('episodes.show', $episode), false)
            ->assertDontSee('Continue An Older Movie');
    }

    public function test_home_hides_continue_watching_for_completed_or_unavailable_media(): void
    {
        $user = User::factory()->create();
        $completedMovie = $this->createMovie('Completed Movie', 'Completed.Movie.mp4');
        $completedProgress = $this->createProgress($user, $completedMovie, 120, 120);
        $completedProgress->update(['completed_at' => now()]);

        $unavailableMovie = $this->createMovie('Unavailable Movie', 'Unavailable.Movie.mp4', false);
        $this->createProgress($user, $unavailableMovie, 30, 120);

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee('class="home-continue-strip"', false)
            ->assertDontSee('class="home-continue-action"', false);
    }

    public function test_authenticated_users_can_search_only_available_movies(): void
    {
        $user = User::factory()->create();
        $matchingMovie = $this->createMovie('The Grand Adventure', 'The.Grand.Adventure.2024.mp4');
        $otherMovie = $this->createMovie('Quiet Night', 'Quiet.Night.mp4');
        $unavailableMovie = $this->createMovie('Hidden Adventure', 'Hidden.Adventure.mp4', false);
        $descriptionMatch = $this->createMovie(
            'A Quiet Evening',
            'Quiet.Evening.mp4',
            true,
            null,
            'A grand adventure for the whole family.',
        );

        $this->actingAs($user)
            ->get(route('home', ['q' => 'Adventure']))
            ->assertOk()
            ->assertSee($matchingMovie->title)
            ->assertSee($descriptionMatch->title)
            ->assertDontSee($otherMovie->title)
            ->assertDontSee($unavailableMovie->title);
    }

    public function test_home_search_shows_manual_source_search_actions_when_no_library_match_exists(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('home', ['q' => 'Unknown Title']))
            ->assertOk()
            ->assertSee('class="home-search-submit" type="submit"', false)
            ->assertSee('No matches in Friends Library')
            ->assertDontSee('Unknown Title Not Found!')
            ->assertDontSee('class="empty-icon"', false)
            ->assertSee("Don't worry. You can download it to Friends Library and enjoy it together.")
            ->assertSee('WE COULDN\'T FIND IT')
            ->assertSee('id="movie-search"', false)
            ->assertDontSee('data-home-search-shortcut', false)
            ->assertDontSee('data-home-library-search-loading', false)
            ->assertSee('Download this movie')
            ->assertSee('data-home-source-search="movie"', false)
            ->assertSee(route('admin.library.movies.source-search'), false)
            ->assertSee('Download this series')
            ->assertSee('data-home-source-search="series"', false)
            ->assertSee(route('admin.library.series.import.search'), false)
            ->assertSee('data-home-source-search-loading', false)
            ->assertSee('data-source-search-results', false)
            ->assertSee('data-home-series-results', false)
            ->assertSee('data-home-download-progress', false)
            ->assertSeeInOrder(['id="movie-search"', 'data-home-download-progress', 'data-library-results'], false)
            ->assertDontSee(route('admin.library.movies.create', ['source_title' => 'Unknown Title']), false)
            ->assertDontSee(route('admin.library.series.create', ['import_query' => 'Unknown Title']), false);

        $this->get(route('home', ['q' => 'Unknown Title', 'type' => 'movies']))
            ->assertSee('Download this movie')
            ->assertSee('data-home-source-search="movie"', false)
            ->assertDontSee('Download this series');

        $this->get(route('home', ['q' => 'Unknown Title', 'type' => 'series']))
            ->assertSee('Download this series')
            ->assertSee('data-home-source-search="series"', false)
            ->assertDontSee('Download this movie');

        $this->get(route('home', ['q' => 'AB']))
            ->assertSee('Download this series')
            ->assertSee('data-home-source-search="series"', false)
            ->assertDontSee('Download this movie');

        $this->get(route('home', ['q' => 'A']))
            ->assertDontSee('Download this movie')
            ->assertDontSee('Download this series');
    }

    public function test_home_search_offers_external_downloads_below_library_matches(): void
    {
        $user = User::factory()->create();
        $movie = $this->createMovie('The Equalizer (2014)', 'The.Equalizer.mp4');

        $this->actingAs($user)
            ->get(route('home', ['q' => 'Equalizer']))
            ->assertOk()
            ->assertSee($movie->title)
            ->assertSee('home-library-import-actions--results', false)
            ->assertSee('Looking for a different title?')
            ->assertSee('Search for it and add it to Friends Library.')
            ->assertSee('data-home-source-search="movie"', false)
            ->assertSee('data-search-query="Equalizer"', false)
            ->assertSee('Download this movie');
    }

    public function test_home_movie_download_starts_search_from_the_current_page(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('home', ['q' => 'Unknown Title']))
            ->assertOk()
            ->assertSee('data-home-source-search="movie"', false)
            ->assertSee('data-search-query="Unknown Title"', false)
            ->assertSee('data-home-source-search-loading', false)
            ->assertDontSee(route('admin.library.movies.create', ['source_title' => 'Unknown Title']), false);
    }

    public function test_members_see_public_links_for_existing_movies_in_source_search_results(): void
    {
        $member = User::factory()->create(['is_admin' => false]);
        $movie = $this->createMovie('Private Movie', 'Private.Movie.mp4');
        $this->mock(MovieSourceAggregator::class)
            ->shouldReceive('search')
            ->once()
            ->with('Private Movie')
            ->andReturn(['matches' => [], 'error' => null]);

        $this->actingAs($member)
            ->get(route('admin.library.movies.source-search', ['title' => 'Private Movie']))
            ->assertOk()
            ->assertSee(route('home').'#movie-search', false)
            ->assertSee(route('movies.show', $movie), false)
            ->assertDontSee(route('admin.library.movies.show', $movie), false)
            ->assertDontSee(route('admin.library.movies.edit', $movie), false);
    }

    public function test_movie_source_search_hides_matches_without_downloadable_qualities(): void
    {
        $this->mock(MovieSourceAggregator::class)
            ->shouldReceive('search')
            ->once()
            ->with('Unavailable Movie')
            ->andReturn([
                'matches' => [[
                    'title' => 'Unavailable Movie',
                    'source_url' => 'https://qfilm.tv/movie/unavailable',
                    'type' => 'movie',
                    'quality_options' => [],
                ]],
                'error' => null,
            ]);
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->get(route('admin.library.movies.source-search', ['title' => 'Unavailable Movie']))
            ->assertOk()
            ->assertSee('No downloadable sources found')
            ->assertSee('Try adding the release year or searching with an alternate title.')
            ->assertDontSee('<h3>Unavailable Movie</h3>', false)
            ->assertDontSee('source-result-card', false)
            ->assertDontSee('No downloadable qualities are available');
    }

    public function test_movie_descriptions_appear_in_the_player_but_not_library_cards(): void
    {
        $movie = $this->createMovie(
            'A Family Favorite',
            'A.Family.Favorite.mp4',
            true,
            null,
            'A heartfelt story about finding your way home.',
        );
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee($movie->description);

        $this->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee($movie->description);
    }

    public function test_movie_descriptions_are_escaped_in_the_player(): void
    {
        $movie = $this->createMovie(
            'Safe Movie Title',
            'Safe.Movie.Title.mp4',
            true,
            null,
            "<script>alert('xss')</script>",
        );
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee('<script>', false);

        $this->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<script>', false);
    }

    public function test_movie_player_restores_progress_for_the_current_user_only(): void
    {
        $movie = $this->createMovie('A Family Favorite', 'A.Family.Favorite.mp4');
        $firstUser = User::factory()->create();
        $secondUser = User::factory()->create();
        $this->createProgress($firstUser, $movie, 145.25, 600);
        $this->createProgress($secondUser, $movie, 18.5, 600);

        $this->actingAs($firstUser)
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('data-resume="145.25"', false);

        $this->actingAs($secondUser)
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('data-resume="18.5"', false)
            ->assertSee(route('movies.stream', $movie));
    }

    public function test_movie_player_exposes_arabic_subtitles_when_imported(): void
    {
        Storage::fake('local');
        $this->mock(MediaSubtitleInspector::class)
            ->shouldReceive('inspect')
            ->once()
            ->andReturn([
                'status' => 'available',
                'format' => 'mov,mp4',
                'streams' => [],
                'burned_in_language' => 'ar',
            ]);
        $subtitlePath = 'movies/Sample.Movie.ar.srt';
        Storage::disk('local')->put($subtitlePath, "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n");
        $movie = $this->createMovie('Sample Movie', 'Sample.Movie.mp4');
        $movie->update([
            'subtitle_path' => $subtitlePath,
            'subtitle_language' => 'ar',
            'source_metadata' => ['selected_provider' => 'QFilm'],
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('Original (AR — Burned-in)')
            ->assertSee('<option value="burned-in"', false)
            ->assertDontSee('data-subtitle-url="'.route('movies.subtitle', $movie).'"', false)
            ->assertDontSee('<track kind="subtitles"', false)
            ->assertDontSee('<option value="legacy"', false);
    }

    public function test_movie_subtitle_endpoint_serves_srt_as_private_webvtt(): void
    {
        Storage::fake('local');
        $subtitlePath = 'movies/Sample.Movie.ar.srt';
        Storage::disk('local')->put($subtitlePath, "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n");
        $movie = $this->createMovie('Sample Movie', 'Sample.Movie.mp4');
        $movie->update(['subtitle_path' => $subtitlePath, 'subtitle_language' => 'ar']);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.subtitle', $movie))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/vtt; charset=UTF-8')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('WEBVTT')
            ->assertSee('00:00:01.000 --> 00:00:02.000', false)
            ->assertSee('مرحبا');
    }

    public function test_unavailable_movies_do_not_serve_subtitles(): void
    {
        $movie = $this->createMovie('Unavailable Movie', 'Unavailable.Movie.mp4', false);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.subtitle', $movie))
            ->assertNotFound();
    }

    public function test_movie_progress_is_saved_separately_for_each_user_and_capped_to_duration(): void
    {
        $movie = $this->createMovie('Movie Night', 'Movie.Night.mp4');
        $firstUser = User::factory()->create();
        $secondUser = User::factory()->create();

        $this->actingAs($firstUser)
            ->postJson(route('movies.progress', $movie), ['position' => 130, 'duration' => 120])
            ->assertOk()
            ->assertJson(['position' => 120, 'completed' => true]);

        $this->actingAs($secondUser)
            ->postJson(route('movies.progress', $movie), ['position' => 40, 'duration' => 120])
            ->assertOk()
            ->assertJson(['position' => 40, 'completed' => false]);

        $this->assertDatabaseHas('movie_watch_progress', [
            'user_id' => $firstUser->id,
            'movie_id' => $movie->id,
            'position_seconds' => 120,
        ]);
        $this->assertDatabaseHas('movie_watch_progress', [
            'user_id' => $secondUser->id,
            'movie_id' => $movie->id,
            'position_seconds' => 40,
        ]);
    }

    public function test_invalid_movie_progress_is_rejected_without_saving(): void
    {
        $movie = $this->createMovie('Movie Night', 'Movie.Night.mp4');
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('movies.progress', $movie), ['position' => -1, 'duration' => 120])
            ->assertUnprocessable()
            ->assertInvalid(['position' => 'The position field must be at least 0.']);

        $this->assertDatabaseCount('movie_watch_progress', 0);
    }

    public function test_authenticated_users_can_request_a_movie_byte_range(): void
    {
        Storage::fake('local');
        $path = 'movies/a-family-favorite.mp4';
        Storage::disk('local')->put($path, '0123456789');
        $movie = $this->createMovie('A Family Favorite', basename($path), true, $path);

        $this->actingAs(User::factory()->create())
            ->withHeader('Range', 'bytes=2-5')
            ->get(route('movies.stream', $movie))
            ->assertStatus(206)
            ->assertHeader('Accept-Ranges', 'bytes')
            ->assertHeader('Content-Range', 'bytes 2-5/10')
            ->assertHeader('Content-Length', '4')
            ->assertHeaderMissing('X-LiteSpeed-Location')
            ->assertHeaderMissing('X-Sendfile')
            ->assertStreamedContent('2345');
    }

    public function test_open_ended_movie_ranges_return_a_bounded_chunk(): void
    {
        Storage::fake('local');
        $maxRangeSize = 8 * 1024 * 1024;
        $path = 'movies/a-large-movie.mp4';
        Storage::disk('local')->put($path, str_repeat('x', $maxRangeSize + 64));
        $movie = $this->createMovie('A Large Movie', basename($path), true, $path);

        $this->actingAs(User::factory()->create())
            ->withHeader('Range', 'bytes=0-')
            ->get(route('movies.stream', $movie))
            ->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-8388607/8388672')
            ->assertHeader('Content-Length', '8388608')
            ->assertStreamedContent(str_repeat('x', $maxRangeSize));
    }

    public function test_large_explicit_movie_ranges_return_a_bounded_chunk(): void
    {
        Storage::fake('local');
        $maxRangeSize = 8 * 1024 * 1024;
        $path = 'movies/a-large-movie.mp4';
        Storage::disk('local')->put($path, str_repeat('x', $maxRangeSize + 64));
        $movie = $this->createMovie('A Large Movie', basename($path), true, $path);

        $this->actingAs(User::factory()->create())
            ->withHeader('Range', 'bytes=0-99999999')
            ->get(route('movies.stream', $movie))
            ->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-8388607/8388672')
            ->assertHeader('Content-Length', '8388608');
    }

    public function test_large_movie_suffix_ranges_return_the_final_bounded_chunk(): void
    {
        Storage::fake('local');
        $maxRangeSize = 8 * 1024 * 1024;
        $path = 'movies/a-large-movie.mp4';
        Storage::disk('local')->put($path, str_repeat('x', $maxRangeSize + 64));
        $movie = $this->createMovie('A Large Movie', basename($path), true, $path);

        $this->actingAs(User::factory()->create())
            ->withHeader('Range', 'bytes=-8388672')
            ->get(route('movies.stream', $movie))
            ->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 64-8388671/8388672')
            ->assertHeader('Content-Length', '8388608');
    }

    public function test_movie_initial_request_uses_native_binary_delivery(): void
    {
        Storage::fake('local');
        $path = 'movies/a-family-favorite.mp4';
        Storage::disk('local')->put($path, '0123456789');
        $movie = $this->createMovie('A Family Favorite', basename($path), true, $path);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.stream', $movie))
            ->assertOk()
            ->assertHeader('Accept-Ranges', 'bytes')
            ->assertHeader('Content-Length', '10')
            ->assertHeader('X-LiteSpeed-Location', Storage::disk('local')->path($path));
    }

    public function test_the_movie_player_uses_the_private_premium_controls(): void
    {
        Storage::fake('local');
        $path = 'movies/a-family-favorite.mp4';
        Storage::disk('local')->put($path, '0123456789');
        $movie = $this->createMovie('A Family Favorite', basename($path), true, $path);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('id="video-frame"', false)
            ->assertDontSee('data-autoplay="1"', false)
            ->assertSee('playsinline preload="metadata"', false)
            ->assertSee('id="episode-player"', false)
            ->assertDontSee('player-tap-glyph', false)
            ->assertSee('class="video-frame is-paused"', false)
            ->assertSee('data-subtitle-style="default"', false)
            ->assertSee('class="video-loading-dots"', false)
            ->assertSee('class="video-loading-message" hidden', false)
            ->assertDontSee('Getting your movie ready')
            ->assertSee('id="play-toggle"', false)
            ->assertSee('id="video-seek"', false)
            ->assertDontSee('id="skip-backward"', false)
            ->assertDontSee('id="skip-forward"', false)
            ->assertSee('id="fullscreen-toggle"', false)
            ->assertSee('data-subtitle-download', false)
            ->assertSee('id="brightness-toggle"', false)
            ->assertSee('preload="metadata"', false)
            ->assertSee(route('movies.stream', $movie), false)
            ->assertSee('poster="'.asset('images/backgrounds/non-friends-player-background.webp').'"', false)
            ->assertDontSee(route('movies.poster', ['movie' => $movie, 'library' => 1]), false)
            ->assertDontSee('controls=""', false);
    }

    public function test_filmohub_movies_use_the_filmohub_subtitle_presentation(): void
    {
        Storage::fake('local');
        $path = 'movies/a-filmohub-movie.mp4';
        Storage::disk('local')->put($path, '0123456789');
        $movie = $this->createMovie('A Filmohub Movie', basename($path), true, $path);
        $movie->update(['source_metadata' => ['selected_provider' => 'Filmohub']]);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('data-subtitle-style="filmohub"', false);
    }

    public function test_the_movie_player_keeps_playback_behind_the_authenticated_stream_when_a_public_mirror_exists(): void
    {
        Storage::fake('local');
        $path = 'movies/a-family-favorite.mp4';
        Storage::disk('local')->put($path, '0123456789');
        $movie = $this->createMovie('A Family Favorite', basename($path), true, $path);
        $movie->update([
            'public_stream_token' => str_repeat('a', 64),
            'public_stream_path' => 'media/movies/'.str_repeat('a', 64).'/a-family-favorite.mp4',
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee(route('movies.stream', $movie), false)
            ->assertDontSee($movie->public_stream_path, false);
    }

    public function test_movie_stream_requires_an_authenticated_session(): void
    {
        $movie = $this->createMovie('A Family Favorite', 'A.Family.Favorite.mp4');

        $this->get(route('movies.stream', $movie))
            ->assertRedirect(route('login'));
    }

    public function test_non_friends_movie_poster_uses_the_cinematic_placeholder(): void
    {
        Storage::fake('local');
        $posterPath = 'movies/A.Family.Favorite.poster.webp';
        Storage::disk('local')->put(
            $posterPath,
            base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEAAUAmJaQAA3AA/v89WAAAAA==', true),
        );
        $movie = $this->createMovie('A Family Favorite', 'A.Family.Favorite.mp4');
        $movie->update(['poster_path' => $posterPath]);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.poster', $movie))
            ->assertRedirect(asset('images/backgrounds/cinematic-movie-placeholder.webp'));
    }

    public function test_movie_poster_falls_back_when_the_webp_sidecar_is_missing(): void
    {
        Storage::fake('local');
        $movie = $this->createMovie('A Family Favorite', 'A.Family.Favorite.mp4');

        $this->actingAs(User::factory()->create())
            ->get(route('movies.poster', $movie))
            ->assertRedirect(asset('images/backgrounds/cinematic-movie-placeholder.webp'));
    }

    public function test_non_friends_movie_poster_ignores_a_stale_sidecar_path(): void
    {
        Storage::fake('local');
        $sidecarPath = 'movies/A.Family.Favorite.poster.webp';
        Storage::disk('local')->put(
            $sidecarPath,
            base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEAAUAmJaQAA3AA/v89WAAAAA==', true),
        );
        $movie = $this->createMovie('A Family Favorite', 'A.Family.Favorite.mp4');
        $movie->update(['poster_path' => 'movies/missing.poster.webp']);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.poster', $movie))
            ->assertRedirect(asset('images/backgrounds/cinematic-movie-placeholder.webp'));
    }

    public function test_library_poster_serves_the_uploaded_movie_sidecar(): void
    {
        Storage::fake('local');
        $sidecarPath = 'movies/A.Family.Favorite.poster.webp';
        Storage::disk('local')->put(
            $sidecarPath,
            base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEAAUAmJaQAA3AA/v89WAAAAA==', true),
        );
        $movie = $this->createMovie('A Family Favorite', 'A.Family.Favorite.mp4');
        $movie->update(['poster_path' => $sidecarPath]);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.poster', ['movie' => $movie, 'library' => 1]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_movie_poster_requires_an_authenticated_session(): void
    {
        $movie = $this->createMovie('A Family Favorite', 'A.Family.Favorite.mp4');

        $this->get(route('movies.poster', $movie))
            ->assertRedirect(route('login'));
    }

    public function test_unavailable_movies_return_not_found(): void
    {
        $movie = $this->createMovie('Unavailable Movie', 'Unavailable.Movie.mp4', false);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.show', $movie))
            ->assertNotFound();
    }

    public function test_authenticated_users_can_download_the_original_movie_file(): void
    {
        Storage::fake('local');
        $path = 'movies/a-family-favorite.mp4';
        $movieContents = str_repeat('x', 8 * 1024 * 1024 + 1);
        Storage::disk('local')->put($path, $movieContents);
        $movie = $this->createMovie('A Family Favorite', basename($path), true, $path);
        $response = app(PrivateMediaLibrary::class)->download(
            $path,
            'a-family-favorite.mp4',
            'video/mp4',
        );
        $this->mock(SubtitleAwareMediaDownload::class)
            ->shouldReceive('download')
            ->once()
            ->withArgs(fn ($requestedMovie, string $selection, string $filename): bool => $requestedMovie instanceof Movie
                && $requestedMovie->is($movie)
                && $selection === 'off'
                && $filename === 'a-family-favorite')
            ->andReturn($response);

        $download = $this->actingAs(User::factory()->create())
            ->get(route('movies.download', $movie))
            ->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertHeaderMissing('Content-Length')
            ->assertHeaderMissing('X-LiteSpeed-Location')
            ->assertHeaderMissing('X-Sendfile')
            ->assertStreamedContent($movieContents);

        $this->assertStringContainsString(
            'attachment; filename=a-family-favorite.mp4',
            (string) $download->headers->get('Content-Disposition'),
        );
        $this->assertStringContainsString('no-store', (string) $download->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $download->headers->get('Cache-Control'));
    }

    private function createMovie(
        string $title,
        string $filename,
        bool $isAvailable = true,
        ?string $diskPath = null,
        ?string $description = null,
    ): Movie {
        return Movie::query()->create([
            'title' => $title,
            'description' => $description,
            'filename' => $filename,
            'disk_path' => $diskPath ?? 'movies/'.$filename,
            'file_size_bytes' => 10,
            'is_available' => $isAvailable,
        ]);
    }

    private function createProgress(User $user, Movie $movie, float $position, float $duration): MovieWatchProgress
    {
        return MovieWatchProgress::query()->create([
            'user_id' => $user->id,
            'movie_id' => $movie->id,
            'position_seconds' => $position,
            'duration_seconds' => $duration,
        ]);
    }

    private function createEpisode(string $title = 'The Pilot'): Episode
    {
        $series = Series::factory()->create([
            'title' => 'Family Series',
            'slug' => 'family-series',
            'is_available' => true,
        ]);

        return $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => $title,
            'filename' => 'Family.Series.S01E01.mp4',
            'disk_path' => 'series/family-series/Season 01/Family.Series.S01E01.mp4',
            'is_available' => true,
        ]);
    }
}
