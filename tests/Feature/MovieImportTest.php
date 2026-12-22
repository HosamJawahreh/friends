<?php

namespace Tests\Feature;

use App\Exceptions\MovieSourceBrowserException;
use App\Jobs\ImportMovie;
use App\Models\Movie;
use App\Models\MovieImport;
use App\Models\User;
use App\Support\InternetArchiveMovieProvider;
use App\Support\MovieImportIdentity;
use App\Support\MovieLibraryWriter;
use App\Support\MovieSourceBrowser;
use App\Support\PosterArtworkGenerator;
use App\Support\WikipediaMovieCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class MovieImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'movie_imports.providers' => ['FaselHD'],
            'cache.default' => 'array',
            'services.ffmpeg_binary' => PHP_BINARY,
            'services.ffprobe_binary' => PHP_BINARY,
            'movie_imports.catalog_enabled' => false,
        ]);
    }

    public function test_search_shows_verified_film_details_when_all_video_sources_time_out(): void
    {
        config([
            'movie_imports.catalog_enabled' => true,
            'movie_imports.providers' => ['FaselHD', 'EgyDead', 'Internet Archive'],
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        Movie::query()->create([
            'title' => 'The Equalizer 3 (2023)', 'description' => '',
            'filename' => 'The.Equalizer.3.2023.mp4', 'disk_path' => 'movies/equalizer-3.mp4',
            'file_size_bytes' => 1_000_000_000, 'is_available' => true,
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'The Equalizer', 'FaselHD,EgyDead', [
            'The Equalizer (2014)',
            'The Equalizer 2 (2018)',
            'The Equalizer 3 (2023)',
        ])
            ->andReturn(['results' => [], 'providers' => [
                ['name' => 'FaselHD', 'status' => 'TIMEOUT'],
                ['name' => 'EgyDead', 'status' => 'TIMEOUT'],
            ]]);
        $this->app->instance(MovieSourceBrowser::class, $browser);
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('search')->once()->andThrow(new \RuntimeException('Connection timed out'));
        $this->app->instance(InternetArchiveMovieProvider::class, $archive);
        $catalog = Mockery::mock(WikipediaMovieCatalog::class);
        $catalog->shouldReceive('search')->once()->with('The Equalizer')->andReturn(collect([2014, 2018, 2023])
            ->map(fn (int $year, int $index): array => [
                'title' => 'The Equalizer'.($index === 0 ? '' : ' '.($index + 1)).' ('.$year.')',
                'year' => (string) $year,
                'description' => 'Verified film description for '.$year.'.',
                'poster' => 'https://upload.wikimedia.org/poster-'.$year.'.jpg',
                'details_url' => 'https://en.wikipedia.org/wiki/Equalizer_'.$year,
            ])->all());
        $this->app->instance(WikipediaMovieCatalog::class, $catalog);

        $response = $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer']));

        $response->assertOk()
            ->assertSee('The Equalizer (2014)')
            ->assertSee('The Equalizer 2 (2018)')
            ->assertSee('The Equalizer 3 (2023)')
            ->assertSee('Verified film description for 2014.')
            ->assertSee('https://upload.wikimedia.org/poster-2023.jpg', false)
            ->assertSee('https://en.wikipedia.org/wiki/Equalizer_2023', false)
            ->assertSee('No verified download source')
            ->assertDontSee('Download to library')
            ->assertDontSee('name="candidate"', false);
        $this->assertSame(2, substr_count($response->getContent(), 'No verified download source'));
    }

    public function test_search_uses_the_canonical_release_title_to_find_a_download_source(): void
    {
        config([
            'movie_imports.catalog_enabled' => true,
            'movie_imports.providers' => ['FaselHD', 'Internet Archive'],
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Joker', 'FaselHD', ['Joker (2019)'])
            ->andReturn(['results' => [], 'providers' => [['name' => 'FaselHD', 'status' => 'TIMEOUT']]]);
        $this->app->instance(MovieSourceBrowser::class, $browser);
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('search')->once()->with('Joker (2019)')
            ->andThrow(new \RuntimeException('Connection timed out'));
        $this->app->instance(InternetArchiveMovieProvider::class, $archive);
        $catalog = Mockery::mock(WikipediaMovieCatalog::class);
        $catalog->shouldReceive('search')->once()->with('Joker')->andReturn([[
            'title' => 'Joker (2019)',
            'year' => '2019',
            'description' => 'A verified description for Joker.',
            'poster' => 'https://upload.wikimedia.org/joker-2019.jpg',
            'details_url' => 'https://en.wikipedia.org/wiki/Joker_(2019_film)',
        ]]);
        $this->app->instance(WikipediaMovieCatalog::class, $catalog);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Joker']))
            ->assertOk()
            ->assertSee('Joker (2019)')
            ->assertSee('A verified description for Joker.')
            ->assertSee('No verified download source')
            ->assertDontSee('Download to library');
    }

    public function test_recent_timeout_is_paused_while_archive_search_continues(): void
    {
        config(['movie_imports.providers' => ['FaselHD', 'Internet Archive']]);
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Joker', 'FaselHD')
            ->andReturn(['results' => [], 'providers' => [['name' => 'FaselHD', 'status' => 'TIMEOUT']]]);
        $browser->shouldReceive('run')->once()->with('search', 'Joker', 'FaselHD')
            ->andReturn(['results' => [], 'providers' => [['name' => 'FaselHD', 'status' => 'NO_RESULTS']]]);
        $this->app->instance(MovieSourceBrowser::class, $browser);
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('search')->times(3)->with('Joker')->andReturn([]);
        $this->app->instance(InternetArchiveMovieProvider::class, $archive);

        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'Joker']))
            ->assertOk()->assertSee('Timed out')->assertSee('Retry timed-out sources');
        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'Joker']))
            ->assertOk()->assertSee('Timed out')->assertSee('No results')->assertSee('Retry timed-out sources');
        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Joker', 'retry_timeouts' => 1]))
            ->assertOk()
            ->assertSee('No results')
            ->assertDontSee('Retry timed-out sources');
    }

    public function test_access_denied_provider_is_checked_again_on_the_next_search(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Joker', 'FaselHD')
            ->andReturn(['results' => [], 'providers' => [['name' => 'FaselHD', 'status' => 'ACCESS_BLOCKED']]]);
        $browser->shouldReceive('run')->once()->with('search', 'Joker', 'FaselHD')
            ->andReturn(['results' => [], 'providers' => [['name' => 'FaselHD', 'status' => 'NO_RESULTS']]]);
        $this->app->instance(MovieSourceBrowser::class, $browser);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Joker']))
            ->assertOk()
            ->assertSee('Access denied')
            ->assertSee('This source denied access on this search.');

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Joker']))
            ->assertOk()
            ->assertSee('No results')
            ->assertDontSee('This source is paused after an earlier access denial.');

        $this->assertFalse(Cache::has('movie-source-blocked:'.md5('FaselHD')));
    }

    public function test_next_search_clears_legacy_boolean_access_denial_cache(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $cacheKey = 'movie-source-blocked:'.md5('FaselHD');
        Cache::put($cacheKey, true, now()->addMinutes(30));
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Joker', 'FaselHD')
            ->andReturn(['results' => [], 'providers' => [['name' => 'FaselHD', 'status' => 'NO_RESULTS']]]);
        $this->app->instance(MovieSourceBrowser::class, $browser);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Joker']))
            ->assertOk()
            ->assertSee('No results');

        $this->assertFalse(Cache::has($cacheKey));
    }

    public function test_browser_infrastructure_timeout_is_not_saved_as_provider_timeout_or_access_blocked(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->andThrow(new MovieSourceBrowserException(
            'The CDP connection timed out.',
            'test-diagnostic',
            [],
            status: 'INFRASTRUCTURE_ERROR',
        ));
        $this->app->instance(MovieSourceBrowser::class, $browser);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Arrival']))
            ->assertOk()
            ->assertSee('Temporarily unavailable')
            ->assertSee('not marked as blocked');

        $this->assertFalse(Cache::has('movie-source-blocked:'.md5('FaselHD')));
    }

    public function test_local_joker_search_shows_the_year_from_its_verified_filename(): void
    {
        config(['movie_imports.providers' => []]);
        $admin = User::factory()->create(['is_admin' => true]);
        Movie::query()->create([
            'title' => 'Joker',
            'filename' => 'Joker.2019.720p.Arabic.Subbed.mp4',
            'disk_path' => 'movies/Joker.2019.720p.Arabic.Subbed.mp4',
            'file_size_bytes' => 1_024_332_434,
            'is_available' => true,
        ]);

        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'Joker']))
            ->assertOk()
            ->assertSee('Joker (2019)')
            ->assertSee('YOUR LIBRARY');
    }

    public function test_old_blocked_provider_cache_is_cleared_and_sources_are_checked_with_archive(): void
    {
        config(['movie_imports.providers' => ['FaselHD', 'EgyDead', 'Internet Archive']]);
        $admin = User::factory()->create(['is_admin' => true]);
        $faselBlockedKey = 'movie-source-blocked:'.md5('FaselHD');
        $egyDeadBlockedKey = 'movie-source-blocked:'.md5('EgyDead');
        Cache::put($faselBlockedKey, 'ACCESS_BLOCKED', now()->addMinutes(30));
        Cache::put($egyDeadBlockedKey, true, now()->addMinutes(30));
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->twice()->with('search', 'Example Film', 'FaselHD,EgyDead')
            ->andReturn([
                'results' => [],
                'providers' => [
                    ['name' => 'FaselHD', 'status' => 'NO_RESULTS'],
                    ['name' => 'EgyDead', 'status' => 'NO_RESULTS'],
                ],
            ]);
        $this->app->instance(MovieSourceBrowser::class, $browser);
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('search')->twice()->with('Example Film')->andReturn([[
            'site' => 'Internet Archive', 'title' => 'Example Film',
            'url' => 'https://archive.org/details/example-film',
            'poster' => 'https://archive.org/services/img/example-film',
        ]]);
        $this->app->instance(InternetArchiveMovieProvider::class, $archive);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'Example Film']))
                ->assertOk()->assertSee('No results')->assertSee('Example Film')
                ->assertDontSee('ACCESS_BLOCKED')
                ->assertDontSee('Retry timed-out sources');

            $this->assertFalse(Cache::has($faselBlockedKey));
            $this->assertFalse(Cache::has($egyDeadBlockedKey));
        }
    }

    public function test_movie_search_allows_more_than_ten_requests_per_minute(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->times(11)->with('search', 'The Matrix', 'FaselHD')
            ->andReturn(['results' => [], 'errors' => []]);
        $this->app->instance(MovieSourceBrowser::class, $browser);

        for ($attempt = 0; $attempt < 11; $attempt++) {
            $this->actingAs($admin)
                ->get(route('admin.library.movies.source-search', ['title' => 'The Matrix']))
                ->assertOk();
        }
    }

    public function test_movie_search_form_includes_hidden_accessible_loading_feedback(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->get(route('admin.library.movies.create'));

        $response->assertOk()
            ->assertSee('data-movie-search-loading', false)
            ->assertSee('role="status"', false)
            ->assertSee('aria-live="polite"', false)
            ->assertSee('Searching movie sources');
        $this->assertMatchesRegularExpression(
            '/<div[^>]*data-movie-search-loading[^>]*\shidden(?:\s|>)/',
            $response->getContent(),
        );
    }

    public function test_search_reports_no_results_timeout_and_provider_error_separately(): void
    {
        config(['movie_imports.providers' => ['FaselHD', 'EgyDead', 'Internet Archive']]);
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Unknown Film', 'FaselHD,EgyDead')
            ->andReturn([
                'results' => [],
                'providers' => [
                    ['name' => 'FaselHD', 'status' => 'NO_RESULTS'],
                    ['name' => 'EgyDead', 'status' => 'TIMEOUT', 'message' => 'Navigation timed out'],
                ],
            ]);
        $this->app->instance(MovieSourceBrowser::class, $browser);
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('search')->once()->andThrow(new \RuntimeException('API malformed response'));
        $this->app->instance(InternetArchiveMovieProvider::class, $archive);

        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'Unknown Film']))
            ->assertOk()
            ->assertSee('SEARCH INCOMPLETE')
            ->assertSee('No results')
            ->assertSee('Timed out')
            ->assertSee('Unavailable')
            ->assertDontSee('Navigation timed out')
            ->assertDontSee('API malformed response');
    }

    public function test_search_uses_one_browser_session_and_preserves_each_source_result(): void
    {
        config(['movie_imports.providers' => ['FaselHD', 'EgyDead']]);
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'The Equalizer', 'FaselHD,EgyDead')
            ->andReturn([
                'results' => [
                    [
                        'site' => 'FaselHD',
                        'title' => 'The Equalizer (2014)',
                        'url' => 'https://web122112x.faselhdx.life/movies/the-equalizer',
                        'poster' => 'https://images.example/fasel-equalizer.jpg',
                        'description' => 'FaselHD synopsis.',
                    ],
                    [
                        'site' => 'EgyDead',
                        'title' => 'The Equalizer (2014)',
                        'url' => 'https://tv10.egydead.live/فيلم-the-equalizer',
                        'poster' => 'https://images.example/egy-equalizer.jpg',
                        'description' => 'EgyDead synopsis.',
                    ],
                ],
                'providers' => [
                    ['name' => 'FaselHD', 'status' => 'SUCCESS'],
                    ['name' => 'EgyDead', 'status' => 'SUCCESS'],
                ],
            ]);
        $this->app->instance(MovieSourceBrowser::class, $browser);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer']))
            ->assertOk()
            ->assertSee('The Equalizer (2014)')
            ->assertSee('FaselHD synopsis.')
            ->assertSee('EgyDead synopsis.')
            ->assertSee('https://images.example/fasel-equalizer.jpg', false)
            ->assertSee('https://images.example/egy-equalizer.jpg', false)
            ->assertSee('FaselHD')
            ->assertSee('EgyDead');
    }

    public function test_search_shows_when_source_page_metadata_could_not_be_verified(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'The Equalizer', 'FaselHD')
            ->andReturn(['results' => [[
                'site' => 'FaselHD',
                'title' => 'The Equalizer',
                'url' => 'https://web122112x.faselhdx.life/movies/the-equalizer',
                'poster' => null,
                'description' => '',
                'metadata_warning' => 'Source details could not be checked; the displayed information comes from the search listing.',
            ]]]);
        $this->app->instance(MovieSourceBrowser::class, $browser);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer']))
            ->assertOk()
            ->assertSee('Source details could not be checked; the displayed information comes from the search listing.');
    }

    public function test_invalid_archive_candidates_are_not_shown_with_an_import_action(): void
    {
        config(['movie_imports.providers' => ['Internet Archive']]);
        Http::preventStrayRequests();
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => [
                ['identifier' => 'equalizer-composer', 'title' => 'The Equalizer', 'mediatype' => 'movies'],
            ]]]),
            'archive.org/metadata/equalizer-composer' => Http::response([
                'metadata' => [
                    'mediatype' => 'movies',
                    'title' => 'The Equalizer',
                    'description' => 'Music composer by an independent artist.',
                ],
                'files' => [[
                    'name' => 'The Equalizer.mp4',
                    'format' => 'MPEG4',
                    'size' => '120000000',
                    'length' => '01:35:00',
                ]],
            ]),
        ]);
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer']))
            ->assertOk()
            ->assertSee('NO MATCHES FOUND')
            ->assertDontSee('Download to library')
            ->assertDontSee('Music composer by an independent artist.');
    }

    public function test_search_renders_the_poster_placeholder_when_a_valid_candidate_has_no_artwork(): void
    {
        config(['movie_imports.providers' => ['Internet Archive']]);
        $admin = User::factory()->create(['is_admin' => true]);
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('search')->once()->with('Example Film')->andReturn([[
            'site' => 'Internet Archive',
            'title' => 'Example Film (2020)',
            'url' => 'https://archive.org/download/example-film/Example%20Film.mp4',
            'poster' => null,
            'description' => 'A story about a small town.',
            'source_file' => 'Example Film.mp4',
        ]]);
        $this->app->instance(InternetArchiveMovieProvider::class, $archive);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Example Film']))
            ->assertOk()
            ->assertSee('Example Film (2020)')
            ->assertSee('Poster unavailable')
            ->assertSee('Archive file: Example Film.mp4')
            ->assertSee('Download to library');
    }

    public function test_archive_candidate_without_license_metadata_can_be_queued_for_its_exact_file(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $candidate = [
            'site' => 'Internet Archive',
            'title' => 'Example Film',
            'url' => 'https://archive.org/download/example-film/Example%20Film.mp4',
            'poster' => null,
            'description' => 'A story about a small town.',
            'source_file' => 'Example Film.mp4',
        ];

        $this->actingAs($admin)
            ->post(route('admin.library.movies.import'), [
                'candidate' => Crypt::encryptString(json_encode($candidate, JSON_THROW_ON_ERROR)),
            ])
            ->assertRedirect(route('admin.library.movies.create'));

        $this->assertDatabaseHas('movie_imports', [
            'user_id' => $admin->id,
            'title' => 'Example Film',
            'source' => 'Internet Archive',
            'source_url' => $candidate['url'],
            'status' => 'queued',
        ]);
    }

    public function test_source_search_keeps_active_download_progress_visible(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'The Equalizer 3 (2023)',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/the-equalizer-3',
            'status' => 'running',
            'phase' => 'Downloading',
            'progress_percent' => 38,
            'downloaded_bytes' => 250_000_000,
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Another Movie', 'FaselHD')
            ->andReturn(['results' => []]);
        $this->app->instance(MovieSourceBrowser::class, $browser);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Another Movie']))
            ->assertOk()
            ->assertSee('Recent downloads')
            ->assertSee($import->title)
            ->assertSee('Downloading')
            ->assertSee('38%');
    }

    public function test_source_search_marks_a_starting_import_as_a_duplicate(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'The Equalizer 3 (2023)',
            'source' => 'FaselHD',
            'source_url' => 'https://web122112x.faselhdx.life/movies/the-equalizer-3',
            'status' => 'starting',
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'The Equalizer 3', 'FaselHD')
            ->andReturn(['results' => [[
                'site' => 'FaselHD',
                'title' => 'The Equalizer 3 (2023)',
                'url' => 'https://web122112x.faselhdx.life/movies/the-equalizer-3',
                'poster' => null,
                'description' => 'An action film.',
            ]]]);
        $this->app->instance(MovieSourceBrowser::class, $browser);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer 3']))
            ->assertOk()
            ->assertSee('Already in the library or download queue.')
            ->assertDontSee('Download to library');
    }

    public function test_partial_search_explains_that_blocked_sources_may_have_more_matches(): void
    {
        config(['movie_imports.providers' => ['FaselHD', 'EgyDead', 'Internet Archive']]);
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'The Matrix', 'FaselHD,EgyDead')
            ->andReturn([
                'results' => [],
                'providers' => [
                    [
                        'name' => 'FaselHD',
                        'status' => 'ACCESS_BLOCKED',
                        'message' => 'ACCESS_BLOCKED: source denied the browser',
                    ],
                    [
                        'name' => 'EgyDead',
                        'status' => 'ACCESS_BLOCKED',
                        'message' => 'ACCESS_BLOCKED: source denied the browser',
                    ],
                ],
            ]);
        $this->app->instance(MovieSourceBrowser::class, $browser);
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('search')->once()->with('The Matrix')->andReturn([]);
        $this->app->instance(InternetArchiveMovieProvider::class, $archive);

        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'The Matrix']))
            ->assertOk()
            ->assertSee('SOURCE AVAILABILITY')
            ->assertSee('Access denied')
            ->assertSee('SEARCH INCOMPLETE')
            ->assertSee('Some sources may have denied access')
            ->assertSee('available sources returned no matches')
            ->assertDontSee('NO MATCHES FOUND')
            ->assertDontSee('ACCESS_BLOCKED: source denied the browser');
    }

    public function test_completed_search_with_no_provider_matches_shows_no_results_state(): void
    {
        config(['movie_imports.providers' => ['FaselHD', 'EgyDead', 'Internet Archive']]);
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Unknown Film', 'FaselHD,EgyDead')
            ->andReturn([
                'results' => [],
                'providers' => [
                    ['name' => 'FaselHD', 'status' => 'NO_RESULTS'],
                    ['name' => 'EgyDead', 'status' => 'NO_RESULTS'],
                ],
            ]);
        $this->app->instance(MovieSourceBrowser::class, $browser);
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('search')->once()->with('Unknown Film')->andReturn([]);
        $this->app->instance(InternetArchiveMovieProvider::class, $archive);

        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'Unknown Film']))
            ->assertOk()
            ->assertSee('NO MATCHES FOUND')
            ->assertSee('No matches for this title')
            ->assertDontSee('SEARCH INCOMPLETE')
            ->assertDontSee('Search temporarily unavailable');
    }

    public function test_total_provider_failure_shows_safe_error_and_diagnostic_reference(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'The Matrix', 'FaselHD')
            ->andThrow(new \RuntimeException('Navigation failed at /private/browser/path'));
        $this->app->instance(MovieSourceBrowser::class, $browser);

        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'The Matrix']))
            ->assertOk()
            ->assertSee('Search temporarily unavailable')
            ->assertSee('We could not reach any movie sources')
            ->assertSee('Diagnostic reference:')
            ->assertDontSee('/private/browser/path');
    }

    public function test_existing_movie_appears_when_source_search_returns_no_results(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Movie::query()->create([
            'title' => 'Joker', 'description' => '', 'filename' => 'joker.mp4',
            'disk_path' => 'movies/joker.mp4', 'poster_path' => null,
            'file_size_bytes' => 1000, 'is_available' => true,
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Joker 2019', 'FaselHD')->andReturn(['results' => [], 'errors' => []]);
        $this->app->instance(MovieSourceBrowser::class, $browser);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Joker 2019']))
            ->assertOk()
            ->assertSee('Already in your library')
            ->assertDontSee('No matching movie was found');
    }

    public function test_existing_movie_matches_a_search_for_words_inside_its_title(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Movie::query()->create([
            'title' => 'Spider-Man: Across the Spider-Verse',
            'description' => '',
            'filename' => 'spider-man-across-the-spider-verse.mp4',
            'disk_path' => 'movies/spider-man-across-the-spider-verse.mp4',
            'poster_path' => null,
            'file_size_bytes' => 1000,
            'is_available' => true,
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Across the Spider-Verse', 'FaselHD')
            ->andReturn(['results' => [], 'errors' => []]);
        $this->app->instance(MovieSourceBrowser::class, $browser);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Across the Spider-Verse']))
            ->assertOk()
            ->assertSee('Spider-Man: Across the Spider-Verse')
            ->assertSee('Already in your library');
    }

    public function test_source_search_failure_is_logged_and_exposed_in_browser_diagnostics(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $error = 'RangeError: WebAssembly.instantiate(): Out of memory at lazyllhttp';
        $diagnosticId = 'c0d7b66a-3bad-49fd-ae46-614456dfbb08';
        $runtimeDiagnostic = [
            'php_sapi' => 'fpm-fcgi',
            'php_memory_limit' => '128M',
            'php_memory_usage_bytes' => 12_345_678,
            'php_memory_peak_usage_bytes' => 23_456_789,
            'php_pid' => 12345,
            'proc_self_cgroup' => '0::/user.slice/php-fpm',
            'proc_self_status' => ['VmPeak' => '100 MB', 'VmSize' => '90 MB', 'VmRSS' => '40 MB', 'Threads' => '1'],
            'node_is_executable' => true,
            'chrome_is_executable' => true,
            'ld_library_path_set' => true,
            'node_options_set' => false,
        ];
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'The Equalizer', 'FaselHD')->andThrow(
            new MovieSourceBrowserException($error, $diagnosticId, $runtimeDiagnostic),
        );
        $this->app->instance(MovieSourceBrowser::class, $browser);
        Log::spy();

        $response = $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer']));

        $response->assertOk()
            ->assertSee($error)
            ->assertSee('console.error', false)
            ->assertSee('data-diagnostic-id=', false)
            ->assertSee('Diagnostic reference:');
        $this->assertMatchesRegularExpression('/data-diagnostic-id="[a-f0-9-]{36}"/', $response->getContent());
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => $message === 'Movie source search failed.'
                && $context['title'] === 'The Equalizer'
                && $context['error'] === $error
                && $context['diagnostic_id'] === $diagnosticId
                && $context['php_fpm_runtime'] === $runtimeDiagnostic,
        );
    }

    public function test_title_search_lists_existing_movie_parts_without_a_year(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        foreach (['The Equalizer', 'The Equalizer 2', 'The Equalizer 3', 'The Equalizers'] as $title) {
            Movie::query()->create([
                'title' => $title, 'description' => '', 'filename' => $title.'.mp4',
                'disk_path' => 'movies/'.$title.'.mp4', 'poster_path' => null,
                'file_size_bytes' => 1000, 'is_available' => true,
            ]);
        }
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'The Equalizer', 'FaselHD')->andReturn(['results' => [], 'errors' => []]);
        $this->app->instance(MovieSourceBrowser::class, $browser);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer']))
            ->assertOk()
            ->assertSee('The Equalizer 2')
            ->assertSee('The Equalizer 3')
            ->assertDontSee('The Equalizers');
    }

    public function test_only_admins_can_search_and_queue_movie_imports(): void
    {
        $member = User::factory()->create(['is_admin' => false]);

        $this->get(route('admin.library.diagnostics.node-undici'))->assertRedirect(route('login'));
        $this->actingAs($member)->get(route('admin.library.movies.source-search', ['title' => 'Joker 2019']))->assertForbidden();
        $this->actingAs($member)->post(route('admin.library.movies.import'), ['candidate' => 'invalid'])->assertForbidden();
        $this->actingAs($member)->get(route('admin.library.diagnostics.node-undici'))->assertForbidden();
    }

    public function test_admin_can_run_temporary_undici_and_chromium_diagnostics(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $nodePath = '/opt/alt/alt-nodejs22/root/usr/bin/node';
        $chromePath = '/home/brandmak/.cache/ms-playwright/chromium_headless_shell-1208/chrome-headless-shell-linux64/chrome-headless-shell';
        $libraryPath = '/home/brandmak/gbm-test/extracted/usr/lib64';
        $inheritedLibraryPath = '/opt/alt/node/lib:/usr/lib64';
        $originalLibraryPath = getenv('LD_LIBRARY_PATH');
        putenv('LD_LIBRARY_PATH='.$inheritedLibraryPath);
        config([
            'movie_imports.node' => $nodePath,
            'movie_imports.chrome' => $chromePath,
            'movie_imports.cdp_url' => 'http://127.0.0.1:9222',
            'movie_imports.ld_library_path' => $libraryPath,
        ]);
        Process::preventStrayProcesses();
        Process::fake(function ($process) use ($chromePath, $libraryPath) {
            if (str_contains(implode(' ', $process->command), 'movie-chrome-diagnostic.mjs')) {
                return Process::result(output: json_encode([
                    'status' => 'failed',
                    'chrome_executable_accessible' => true,
                    'configured_library_directory_accessible' => true,
                    'navigation_succeeded' => false,
                    'node_rlimit_as' => ['soft' => '2146435072', 'hard' => '2146435072'],
                    'chrome_pid' => 1357,
                    'chrome_exit_code' => 1,
                    'chrome_exit_signal' => null,
                    'chrome_rlimit_as' => ['soft' => '2146435072', 'hard' => '2146435072'],
                    'rlimit_as_matches' => true,
                    'cdp_port_ever_available' => false,
                    'launch_exception' => [
                        'name' => 'Error',
                        'message' => 'CDP connection failed for '.$chromePath,
                        'stack' => 'Error: CDP connection failed at '.$chromePath.':1:1',
                    ],
                    'spawn_exception' => null,
                    'browser_logs' => [
                        ['type' => 'warning', 'message' => 'Chromium log mentions '.$libraryPath],
                    ],
                    'stderr' => 'Chromium stderr mentions '.$chromePath,
                    'stderr_truncated' => false,
                    'direct_test' => [
                        'pid' => 2468,
                        'exit_code' => 0,
                        'exit_signal' => null,
                        'spawn_error' => null,
                        'stdout' => '<html><body></body></html>',
                        'stdout_truncated' => false,
                        'stderr' => 'dump-dom stderr mentions '.$libraryPath,
                        'stderr_truncated' => false,
                        'rlimit_as' => ['soft' => '2146435072', 'hard' => '2146435072'],
                        'cdp_port_ever_available' => false,
                        'timed_out' => false,
                    ],
                ], JSON_THROW_ON_ERROR), exitCode: 1);
            }

            return Process::result(output: json_encode([
                'undici_status' => 'UNDICI_WASM_OK',
                'failure' => null,
                'node_version' => 'v22.24.0',
                'node_options_set' => false,
                'node_options_memory_flags' => [],
                'v8_heap_limit_bytes' => 4_294_967_296,
                'proc_self_limits' => 'Max address space         unlimited',
                'cgroup_memory_usage' => '1000000',
                'cgroup_memory_limit' => 'max',
            ], JSON_THROW_ON_ERROR));
        });

        try {
            $response = $this->actingAs($admin)
                ->get(route('admin.library.diagnostics.node-undici'))
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('undici_status', 'UNDICI_WASM_OK')
                ->assertJsonPath('node_version', 'v22.24.0')
                ->assertJsonPath('node_options_memory_flags', [])
                ->assertJsonPath('cgroup_memory_limit', 'max')
                ->assertJsonPath('chromium.status', 'failed')
                ->assertJsonPath('chromium.chrome_executable_accessible', true)
                ->assertJsonPath('chromium.configured_library_directory_accessible', true)
                ->assertJsonPath('chromium.launch_exception.name', 'Error')
                ->assertJsonPath('chromium.launch_exception.message', 'CDP connection failed for [redacted]')
                ->assertJsonPath('chromium.launch_exception.stack', 'Error: CDP connection failed at [redacted]:1:1')
                ->assertJsonPath('chromium.browser_logs.0.type', 'warning')
                ->assertJsonPath('chromium.stderr', 'Chromium stderr mentions [redacted]')
                ->assertJsonPath('chromium.chrome_pid', 1357)
                ->assertJsonPath('chromium.chrome_exit_code', 1)
                ->assertJsonPath('chromium.chrome_exit_signal', null)
                ->assertJsonPath('chromium.cdp_port_ever_available', false)
                ->assertJsonPath('chromium.rlimit_as_matches', true)
                ->assertJsonPath('chromium.direct_test.exit_code', 0)
                ->assertJsonPath('chromium.direct_test.stdout', '<html><body></body></html>')
                ->assertJsonPath('chromium.direct_test.stderr', 'dump-dom stderr mentions [redacted]')
                ->assertJsonPath('chromium.node_exit_code', 1);

            Process::assertRan(fn ($process): bool => $process->command[0] === $nodePath
                && $process->command[1] === '--disable-wasm-trap-handler'
                && $process->command[2] === '--input-type=module'
                && $process->command[3] === '-e'
                && str_contains($process->command[4], "import { getHeapStatistics } from 'node:v8'")
                && str_contains($process->command[4], "fetch('http://127.0.0.1:49151'")
                && ! str_contains($process->command[4], 'playwright-core')
                && ($process->environment['MOVIE_SOURCE_CHROME'] ?? null) === $chromePath
                && ($process->environment['MOVIE_SOURCE_CDP_URL'] ?? null) === 'http://127.0.0.1:9222'
                && ($process->environment['LD_LIBRARY_PATH'] ?? null) === $libraryPath.PATH_SEPARATOR.$inheritedLibraryPath);

            Process::assertRan(fn ($process): bool => $process->command === [
                $nodePath,
                '--disable-wasm-trap-handler',
                base_path('scripts/movie-chrome-diagnostic.mjs'),
            ] && ($process->environment['MOVIE_SOURCE_CHROME'] ?? null) === $chromePath
                && ($process->environment['MOVIE_SOURCE_CDP_URL'] ?? null) === 'http://127.0.0.1:9222'
                && ($process->environment['LD_LIBRARY_PATH'] ?? null) === $libraryPath.PATH_SEPARATOR.$inheritedLibraryPath);

            foreach ([$chromePath, $libraryPath] as $sensitivePath) {
                $this->assertStringNotContainsString($sensitivePath, $response->getContent());
            }
        } finally {
            if ($originalLibraryPath === false) {
                putenv('LD_LIBRARY_PATH');
            } else {
                putenv('LD_LIBRARY_PATH='.$originalLibraryPath);
            }
        }
    }

    public function test_admin_can_preview_a_movie_and_create_a_direct_import(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $candidate = [
            'site' => 'FaselHD',
            'title' => 'Example Movie 2019',
            'url' => 'https://web122118x.faselhdx.life/movies/example-movie-2019',
            'poster' => 'https://static.faselhdcdn.com/example.jpg',
            'description' => 'A short source synopsis for the example movie. <img src=x onerror=alert(1)>',
        ];
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('search', 'Example Movie 2019', 'FaselHD')->andReturn(['results' => [$candidate], 'errors' => []]);
        $this->app->instance(MovieSourceBrowser::class, $browser);

        $this->actingAs($admin)
            ->get(route('admin.library.movies.source-search', ['title' => 'Example Movie 2019']))
            ->assertOk()
            ->assertSee('Example Movie 2019')
            ->assertSee('A short source synopsis for the example movie.')
            ->assertDontSee('<img src=x', false)
            ->assertDontSee('onerror', false)
            ->assertSee('Download to library');

        $this->actingAs($admin)
            ->post(route('admin.library.movies.import'), ['candidate' => Crypt::encryptString(json_encode($candidate))])
            ->assertRedirect(route('admin.library.movies.create'));

        $this->assertDatabaseHas('movie_imports', [
            'title' => 'Example Movie 2019',
            'description' => 'A short source synopsis for the example movie.',
            'status' => 'queued',
        ]);
        Queue::assertPushed(ImportMovie::class, fn (ImportMovie $job): bool => $job->importId === MovieImport::query()->firstOrFail()->getKey()
            && $job->connection === 'background');
    }

    public function test_admin_can_queue_a_movie_on_faselhd_canonical_host(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        $candidate = [
            'site' => 'FaselHD',
            'title' => 'Example Movie 2020',
            'url' => 'https://www.faselhd.cc/movies/example-movie-2020',
            'poster' => '',
        ];

        $this->actingAs($admin)
            ->post(route('admin.library.movies.import'), ['candidate' => Crypt::encryptString(json_encode($candidate))])
            ->assertRedirect(route('admin.library.movies.create'));

        $this->assertDatabaseHas('movie_imports', [
            'title' => 'Example Movie 2020',
            'source_url' => 'https://www.faselhd.cc/movies/example-movie-2020',
            'status' => 'queued',
        ]);
        Queue::assertPushed(ImportMovie::class);
    }

    public function test_existing_movie_is_not_queued_again(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        Movie::query()->create([
            'title' => 'Joker', 'description' => '', 'filename' => 'joker.mp4',
            'disk_path' => 'movies/joker.mp4', 'poster_path' => null,
            'file_size_bytes' => 1000, 'is_available' => true,
        ]);
        $candidate = [
            'site' => 'FaselHD', 'title' => 'فيلم Joker 2019 مترجم',
            'url' => 'https://web122118x.faselhdx.life/movies/joker-2019', 'poster' => '',
        ];

        $this->actingAs($admin)
            ->post(route('admin.library.movies.import'), ['candidate' => Crypt::encryptString(json_encode($candidate))])
            ->assertSessionHasErrors('candidate');

        $this->assertDatabaseCount('movie_imports', 0);
        Queue::assertNothingPushed();
    }

    public function test_source_failure_never_publishes_a_partial_movie(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->getKey(), 'title' => 'Unavailable Film 2019',
            'source' => 'FaselHD', 'source_url' => 'https://web122118x.faselhdx.life/movies/unavailable-film-2019',
            'status' => 'queued',
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('resolve', $import->source_url)->andThrow(new \RuntimeException('Player unavailable'));
        $browser->shouldReceive('run')->once()->with('search', $import->title, 'EgyDead')->andReturn(['results' => []]);

        (new ImportMovie($import->getKey()))->handle($browser, app(InternetArchiveMovieProvider::class), app(MovieImportIdentity::class), app(MovieLibraryWriter::class), app(PosterArtworkGenerator::class));

        $this->assertDatabaseHas('movie_imports', ['id' => $import->getKey(), 'status' => 'failed']);
        $this->assertDatabaseCount('movies', 0);
        Storage::disk('local')->assertEmpty();
    }

    public function test_archive_import_downloads_from_the_direct_file_url_without_launching_a_browser(): void
    {
        Storage::fake('local');
        Process::preventStrayProcesses();
        Process::fake(fn () => Process::result(errorOutput: 'Source probe failed.', exitCode: 1));
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->getKey(),
            'title' => 'Public Domain Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/public-domain-film',
            'status' => 'queued',
        ]);
        $directFileUrl = 'https://archive.org/download/public-domain-film/film.mp4';
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldNotReceive('run');
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('resolve')->once()->with($import->source_url)->andReturn([
            'site' => 'Internet Archive',
            'variants' => [['quality' => 720, 'url' => $directFileUrl]],
        ]);

        (new ImportMovie($import->getKey()))->handle($browser, $archive, app(MovieImportIdentity::class), app(MovieLibraryWriter::class), app(PosterArtworkGenerator::class));

        $this->assertDatabaseHas('movie_imports', ['id' => $import->getKey(), 'status' => 'failed']);
        $this->assertStringContainsString('Source movie duration could not be verified.', $import->fresh()->error);
        $this->assertStringContainsString('Diagnostic reference:', $import->fresh()->error);
        Process::assertRan(fn ($process): bool => $process->command[0] === PHP_BINARY
            && in_array($directFileUrl, $process->command, true));
    }

    public function test_https_imports_verify_tls_and_use_the_configured_ca_file_before_input(): void
    {
        Storage::fake('local');
        Process::preventStrayProcesses();
        $caFile = '/etc/test-certs/ca bundle.pem';
        config(['services.ffmpeg_ca_file' => $caFile]);
        Process::fake(function ($process) {
            return in_array('-show_entries', $process->command, true)
                ? Process::result(output: '5700')
                : Process::result(exitCode: 8);
        });
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->getKey(),
            'title' => 'Public Domain Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/public-domain-film',
            'status' => 'queued',
        ]);
        $directFileUrl = 'https://archive.org/download/public-domain-film/film.mp4';
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldNotReceive('run');
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('resolve')->once()->with($import->source_url)->andReturn([
            'site' => 'Internet Archive',
            'variants' => [['quality' => 720, 'url' => $directFileUrl]],
        ]);

        (new ImportMovie($import->getKey()))->handle($browser, $archive, app(MovieImportIdentity::class), app(MovieLibraryWriter::class), app(PosterArtworkGenerator::class));

        $this->assertDatabaseHas('movie_imports', ['id' => $import->getKey(), 'status' => 'failed']);
        Process::assertRan(function ($process) use ($directFileUrl, $caFile): bool {
            $inputIndex = array_search('-i', $process->command, true);
            $verifyIndex = array_search('-tls_verify', $process->command, true);
            $caFileIndex = array_search('-ca_file', $process->command, true);

            return in_array('-show_entries', $process->command, true)
                && $inputIndex !== false
                && $verifyIndex !== false
                && $caFileIndex !== false
                && $verifyIndex < $inputIndex
                && $process->command[$verifyIndex + 1] === '1'
                && $caFileIndex < $inputIndex
                && $process->command[$caFileIndex + 1] === $caFile
                && $process->command[$inputIndex + 1] === $directFileUrl;
        });
        Process::assertRan(function ($process) use ($directFileUrl, $caFile): bool {
            $inputIndex = array_search('-i', $process->command, true);
            $verifyIndex = array_search('-tls_verify', $process->command, true);
            $caFileIndex = array_search('-ca_file', $process->command, true);

            return in_array('-fs', $process->command, true)
                && $inputIndex !== false
                && $verifyIndex !== false
                && $caFileIndex !== false
                && $verifyIndex < $inputIndex
                && $process->command[$verifyIndex + 1] === '1'
                && $caFileIndex < $inputIndex
                && $process->command[$caFileIndex + 1] === $caFile
                && $process->command[$inputIndex + 1] === $directFileUrl;
        });
    }

    public function test_https_imports_still_verify_tls_when_no_ca_file_is_configured(): void
    {
        Storage::fake('local');
        Process::preventStrayProcesses();
        config(['services.ffmpeg_ca_file' => null]);
        Process::fake(fn () => Process::result(exitCode: 8));
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->getKey(),
            'title' => 'Public Domain Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/public-domain-film',
            'status' => 'queued',
        ]);
        $directFileUrl = 'https://archive.org/download/public-domain-film/film.mp4';
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldNotReceive('run');
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('resolve')->once()->with($import->source_url)->andReturn([
            'site' => 'Internet Archive',
            'variants' => [['quality' => 720, 'url' => $directFileUrl, 'duration' => 5700]],
        ]);

        (new ImportMovie($import->getKey()))->handle($browser, $archive, app(MovieImportIdentity::class), app(MovieLibraryWriter::class), app(PosterArtworkGenerator::class));

        $this->assertDatabaseHas('movie_imports', ['id' => $import->getKey(), 'status' => 'failed']);
        Process::assertRan(function ($process) use ($directFileUrl): bool {
            $inputIndex = array_search('-i', $process->command, true);
            $verifyIndex = array_search('-tls_verify', $process->command, true);

            return in_array('-fs', $process->command, true)
                && $inputIndex !== false
                && $verifyIndex !== false
                && $verifyIndex < $inputIndex
                && $process->command[$verifyIndex + 1] === '1'
                && ! in_array('-ca_file', $process->command, true)
                && $process->command[$inputIndex + 1] === $directFileUrl;
        });
    }

    public function test_import_download_uses_the_same_two_gib_limit_as_movie_uploads(): void
    {
        Storage::fake('local');
        Process::preventStrayProcesses();
        Process::fake(fn () => Process::result(
            errorOutput: 'Source unavailable at https://archive.org/download/private?token=example.',
            exitCode: 1,
        ));
        Log::spy();
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->getKey(),
            'title' => 'Public Domain Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/public-domain-film',
            'status' => 'queued',
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldNotReceive('run');
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('resolve')->once()->with($import->source_url)->andReturn([
            'site' => 'Internet Archive',
            'variants' => [[
                'quality' => 720,
                'url' => 'https://archive.org/download/public-domain-film/film.mp4',
                'duration' => 5700,
            ]],
        ]);

        (new ImportMovie($import->getKey()))->handle($browser, $archive, app(MovieImportIdentity::class), app(MovieLibraryWriter::class), app(PosterArtworkGenerator::class));

        $this->assertDatabaseHas('movie_imports', ['id' => $import->getKey(), 'status' => 'failed']);
        $this->assertStringContainsString('Diagnostic reference:', $import->fresh()->error);
        $this->assertStringContainsString('Source unavailable at [URL]', $import->fresh()->error);
        $this->assertStringNotContainsString('token=', $import->fresh()->error);
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => $message === 'Movie import source attempt failed.'
                && $context['import_id'] === $import->getKey()
                && $context['source_host'] === 'archive.org'
                && $context['process_exit_code'] === 1
                && $context['stderr'] === 'Source unavailable at [URL]'
                && ! str_contains($context['stderr'], 'token=')
                && preg_match('/^[a-f0-9-]{36}$/', $context['diagnostic_id']) === 1,
        );
        Process::assertRan(function ($process): bool {
            $sizeLimitIndex = array_search('-fs', $process->command, true);

            return $process->command[0] === PHP_BINARY
                && $sizeLimitIndex !== false
                && $process->command[$sizeLimitIndex + 1] === '2147483648';
        });
    }

    public function test_failed_download_without_stderr_shows_ffmpeg_exit_code_and_received_bytes(): void
    {
        Storage::fake('local');
        Process::preventStrayProcesses();
        Process::fake(fn () => Process::result(exitCode: 8));
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->getKey(),
            'title' => 'Unavailable Public Domain Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/unavailable-public-domain-film',
            'status' => 'queued',
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldNotReceive('run');
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('resolve')->once()->with($import->source_url)->andReturn([
            'site' => 'Internet Archive',
            'variants' => [[
                'quality' => 720,
                'url' => 'https://archive.org/download/unavailable-public-domain-film/film.mp4',
                'duration' => 5700,
            ]],
        ]);

        (new ImportMovie($import->getKey()))->handle($browser, $archive, app(MovieImportIdentity::class), app(MovieLibraryWriter::class), app(PosterArtworkGenerator::class));

        $this->assertDatabaseHas('movie_imports', ['id' => $import->getKey(), 'status' => 'failed']);
        $error = $import->fresh()->error;
        $this->assertStringContainsString('FFmpeg exit code 8; 0 bytes received', $error);
        $this->assertStringContainsString('Diagnostic reference:', $error);
    }

    public function test_missing_ffmpeg_path_is_reported_with_configuration_guidance(): void
    {
        Storage::fake('local');
        Process::preventStrayProcesses();
        config(['services.ffmpeg_binary' => null]);

        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->getKey(),
            'title' => 'Unavailable Public Domain Film',
            'source' => 'Internet Archive',
            'source_url' => 'https://archive.org/details/unavailable-public-domain-film',
            'status' => 'queued',
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldNotReceive('run');
        $archive = Mockery::mock(InternetArchiveMovieProvider::class);
        $archive->shouldReceive('resolve')->once()->with($import->source_url)->andReturn([
            'site' => 'Internet Archive',
            'variants' => [[
                'quality' => 720,
                'url' => 'https://archive.org/download/unavailable-public-domain-film/film.mp4',
                'duration' => 5700,
            ]],
        ]);
        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->once()->with('ffmpeg')->andReturn(null);

        (new ImportMovie($import->getKey()))->handle(
            $browser,
            $archive,
            app(MovieImportIdentity::class),
            app(MovieLibraryWriter::class),
            app(PosterArtworkGenerator::class),
            $finder,
        );

        $this->assertDatabaseHas('movie_imports', ['id' => $import->getKey(), 'status' => 'failed']);
        $this->assertStringContainsString(
            'FFmpeg is unavailable to PHP. Set FFMPEG_BINARY to its full server path.',
            $import->fresh()->error,
        );
    }

    public function test_already_running_import_is_not_claimed_or_processed_again(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->getKey(), 'title' => 'Running Film 2019',
            'source' => 'FaselHD', 'source_url' => 'https://web122118x.faselhdx.life/movies/running-film-2019',
            'status' => 'running', 'phase' => 'Downloading', 'progress_percent' => 42,
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldNotReceive('run');

        (new ImportMovie($import->getKey()))->handle($browser, app(InternetArchiveMovieProvider::class), app(MovieImportIdentity::class), app(MovieLibraryWriter::class), app(PosterArtworkGenerator::class));

        $this->assertDatabaseHas('movie_imports', [
            'id' => $import->getKey(),
            'status' => 'running',
            'phase' => 'Downloading',
            'progress_percent' => 42,
        ]);
    }

    public function test_starting_import_is_claimed_only_by_direct_execution(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->getKey(), 'title' => 'Starting Film 2019',
            'source' => 'FaselHD', 'source_url' => 'https://web122118x.faselhdx.life/movies/starting-film-2019',
            'status' => 'starting',
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('resolve', $import->source_url)->andReturn(['variants' => []]);
        $browser->shouldReceive('run')->once()->with('search', $import->title, 'EgyDead')->andReturn(['results' => []]);

        (new ImportMovie($import->getKey()))->handle($browser, app(InternetArchiveMovieProvider::class), app(MovieImportIdentity::class), app(MovieLibraryWriter::class), app(PosterArtworkGenerator::class));

        $this->assertDatabaseHas('movie_imports', ['id' => $import->getKey(), 'status' => 'starting']);

        (new ImportMovie($import->getKey(), true))->handle($browser, app(InternetArchiveMovieProvider::class), app(MovieImportIdentity::class), app(MovieLibraryWriter::class), app(PosterArtworkGenerator::class));

        $this->assertDatabaseHas('movie_imports', ['id' => $import->getKey(), 'status' => 'failed']);
    }

    public function test_import_job_stops_before_continuing_when_cancelled_during_source_resolution(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->getKey(), 'title' => 'Cancelled Film 2019',
            'source' => 'FaselHD', 'source_url' => 'https://web122118x.faselhdx.life/movies/cancelled-film-2019',
            'status' => 'queued',
        ]);
        $browser = Mockery::mock(MovieSourceBrowser::class);
        $browser->shouldReceive('run')->once()->with('resolve', $import->source_url)
            ->andReturnUsing(function () use ($import): array {
                $import->delete();

                return ['variants' => []];
            });

        (new ImportMovie($import->getKey()))->handle($browser, app(InternetArchiveMovieProvider::class), app(MovieImportIdentity::class), app(MovieLibraryWriter::class), app(PosterArtworkGenerator::class));

        $this->assertDatabaseMissing('movie_imports', ['id' => $import->getKey()]);
        $this->assertDatabaseCount('movies', 0);
        Storage::disk('local')->assertEmpty();
    }
}
