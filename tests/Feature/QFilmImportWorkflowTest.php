<?php

namespace Tests\Feature;

use App\Jobs\ImportMovie;
use App\Models\Movie;
use App\Models\MovieImport;
use App\Models\User;
use App\Support\MovieImportProcessLauncher;
use App\Support\MovieLibraryWriter;
use Illuminate\Cache\CacheManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QFilmImportWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['movie_imports.providers.akwam_enabled' => false]);
    }

    public function test_qfilm_search_runs_directly_in_laravel_while_imports_are_independent(): void
    {
        Http::fake([
            'qfilm.tv/browse.php*' => Http::response('<a class="title-card" href="/movie/2e4b1526d">The Equalizer</a>', 200),
            'qfilm.tv/movie/2e4b1526d' => Http::response($this->movieHtml(), 200),
            'qfilm.tv/download/movie/2e4b1526d' => Http::response('<a href="https://liiivideo.com/dl/real720_h">720p 1.2 GB direct</a>', 200),
            'v3-cinemeta.strem.io/catalog/movie/top/search=The%20Equalizer.json' => Http::response(['metas' => []], 200),
        ]);
        Http::preventStrayRequests();
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($admin)->get(route('admin.library.movies.source-search', [
            'title' => 'The Equalizer',
        ]));

        $response->assertOk()
            ->assertSee('The Equalizer')
            ->assertSee('Available qualities')
            ->assertSee('Download quality for The Equalizer')
            ->assertSee('Download movie')
            ->assertSee('name="variant"', false)
            ->assertSee('name="_token"', false)
            ->assertSee(route('admin.library.movies.import'), false)
            ->assertDontSee('QFilm');
    }

    public function test_search_results_show_live_download_status_when_the_total_size_is_not_known_yet(): void
    {
        Http::fake([
            'qfilm.tv/browse.php*' => Http::response('<a class="title-card" href="/movie/2e4b1526d">The Equalizer</a>', 200),
            'qfilm.tv/movie/2e4b1526d' => Http::response($this->movieHtml(), 200),
            'qfilm.tv/download/movie/2e4b1526d' => Http::response('<a href="https://liiivideo.com/dl/real720_h">720p 1.2 GB direct</a>', 200),
            'v3-cinemeta.strem.io/catalog/movie/top/search=The%20Equalizer.json' => Http::response(['metas' => []], 200),
        ]);
        Http::preventStrayRequests();
        $admin = User::factory()->create(['is_admin' => true]);
        MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'The Shawshank Redemption (1994)',
            'description' => 'A prisoner forms a friendship.',
            'source' => 'QFilm',
            'source_url' => 'https://qfilm.tv/movie/kPVvBscE',
            'status' => 'running',
            'phase' => 'Downloading',
            'progress_percent' => 0,
            'downloaded_bytes' => 25_690_112,
            'total_bytes' => null,
            'source_metadata' => ['selected_quality' => '720p'],
            'idempotency_key' => 'qfilm-shawshank-progress-test',
        ]);
        MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Completed film (1994)',
            'description' => 'A completed import.',
            'source' => 'QFilm',
            'source_url' => 'https://qfilm.tv/movie/completed',
            'status' => 'complete',
            'phase' => 'Complete',
            'progress_percent' => 100,
            'downloaded_bytes' => 1_000_000_000,
            'total_bytes' => 1_000_000_000,
            'source_metadata' => ['selected_quality' => '720p'],
            'idempotency_key' => 'qfilm-completed-progress-hidden-test',
        ]);
        MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Ride Along (2014)',
            'description' => 'A measured transfer.',
            'source' => 'QFilm',
            'source_url' => 'https://qfilm.tv/movie/ride-along',
            'status' => 'running',
            'phase' => 'Downloading',
            'progress_percent' => 50,
            'downloaded_bytes' => 524_288_000,
            'total_bytes' => 1_048_576_000,
            'source_metadata' => ['selected_quality' => '720p'],
            'idempotency_key' => 'qfilm-known-size-progress-test',
        ]);

        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer']))
            ->assertOk()
            ->assertSee('Recent downloads')
            ->assertSee('24.5 MB transferred · total size unknown')
            ->assertSee('Transfer is active. The source has not confirmed the full file size yet.')
            ->assertSee('500.0 MB transferred / 1,000.0 MB total')
            ->assertSee('500.0 MB remaining')
            ->assertSee('50%')
            ->assertDontSee('Completed film (1994)')
            ->assertSee('Downloading')
            ->assertSee('data-import-track', false)
            ->assertSee('data-import-refresh', false);
    }

    public function test_search_results_keep_a_failed_download_visible_with_retry_actions(): void
    {
        Http::fake([
            'qfilm.tv/browse.php*' => Http::response('<a class="title-card" href="/movie/2e4b1526d">The Equalizer</a>', 200),
            'qfilm.tv/movie/2e4b1526d' => Http::response($this->movieHtml(), 200),
            'qfilm.tv/download/movie/2e4b1526d' => Http::response('<a href="https://liiivideo.com/dl/real720_h">720p 1.2 GB direct</a>', 200),
            'v3-cinemeta.strem.io/catalog/movie/top/search=The%20Equalizer.json' => Http::response(['metas' => []], 200),
        ]);
        Http::preventStrayRequests();
        $admin = User::factory()->create(['is_admin' => true]);
        MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'Failed movie (2014)',
            'description' => 'A failed import.',
            'source' => 'QFilm',
            'source_url' => 'https://qfilm.tv/movie/failed',
            'status' => 'failed',
            'phase' => 'Failed',
            'progress_percent' => 0,
            'downloaded_bytes' => 0,
            'source_metadata' => [
                'selected_quality' => '720p',
                'selected_download_page_url' => 'https://qfilm.tv/download/movie/failed',
            ],
            'error' => 'The source media could not be downloaded.',
            'idempotency_key' => 'qfilm-failed-download-visible-test',
        ]);

        $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer']))
            ->assertOk()
            ->assertSee('Failed movie (2014)')
            ->assertSee('The source media could not be downloaded.')
            ->assertSee('Retry download')
            ->assertSee('Remove failed import');
    }

    public function test_queued_download_returns_to_search_results_when_the_cache_is_unavailable(): void
    {
        Http::fake([
            'qfilm.tv/browse.php*' => Http::response('<a class="title-card" href="/movie/2e4b1526d">The Equalizer</a>', 200),
            'qfilm.tv/movie/2e4b1526d' => Http::response($this->movieHtml(), 200),
            'qfilm.tv/download/movie/2e4b1526d' => Http::response('<a href="https://liiivideo.com/dl/real720_h">720p 1.2 GB direct</a>', 200),
            'v3-cinemeta.strem.io/catalog/movie/top/search=The%20Equalizer.json' => Http::response(['metas' => []], 200),
        ]);
        Http::preventStrayRequests();
        $launcher = \Mockery::mock(MovieImportProcessLauncher::class);
        $launcher->shouldReceive('launch')->once()->andReturn(8172);
        $this->app->instance(MovieImportProcessLauncher::class, $launcher);
        $cache = new class($this->app) extends CacheManager
        {
            public function put($key, $value, $ttl = null): bool
            {
                if (str_starts_with((string) $key, 'qfilm:')) {
                    throw new \RuntimeException('Cache unavailable.');
                }

                return parent::__call('put', [$key, $value, $ttl]);
            }

            public function get($key, $default = null): mixed
            {
                if (str_starts_with((string) $key, 'qfilm:')) {
                    throw new \RuntimeException('Cache unavailable.');
                }

                return parent::__call('get', [$key, $default]);
            }
        };
        $this->app->instance('cache', $cache);
        Cache::clearResolvedInstance('cache');
        $admin = User::factory()->create(['is_admin' => true]);
        $searchResponse = $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer']))
            ->assertOk();

        $this->assertSame(1, preg_match('/name="candidate"\s+value="([^"]+)"/', $searchResponse->getContent(), $matches));
        $candidate = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);

        $this->followingRedirects()->post(route('admin.library.movies.import'), [
            'candidate' => $candidate,
            'variant' => 0,
        ])->assertOk()->assertSee('Download queued')->assertSee('Recent downloads');

        Http::assertSentCount(4);
        $this->assertSame(1, MovieImport::query()->count());
    }

    public function test_qfilm_search_persists_verified_cinemeta_poster_and_description_for_import(): void
    {
        Http::fake([
            'qfilm.tv/browse.php*' => Http::response('<a class="title-card" href="/movie/2e4b1526d">The Equalizer</a>', 200),
            'qfilm.tv/movie/2e4b1526d' => Http::response($this->movieHtml(), 200),
            'qfilm.tv/download/movie/2e4b1526d' => Http::response('<a href="https://liiivideo.com/dl/real720_h">720p 1.2 GB direct</a>', 200),
            'v3-cinemeta.strem.io/catalog/movie/top/search=The%20Equalizer.json' => Http::response(['metas' => [
                ['id' => 'tt0455944', 'type' => 'movie', 'name' => 'The Equalizer', 'releaseInfo' => '2014'],
            ]], 200),
            'v3-cinemeta.strem.io/meta/movie/tt0455944.json' => Http::response(['meta' => [
                'id' => 'tt0455944',
                'name' => 'The Equalizer',
                'year' => '2014',
                'description' => 'A man protects a young girl from violent gangsters.',
                'poster' => 'https://images.metahub.space/poster/small/tt0455944/img',
            ]], 200),
        ]);
        Http::preventStrayRequests();
        $launcher = \Mockery::mock(MovieImportProcessLauncher::class);
        $launcher->shouldReceive('launch')->once()->andReturn(8172);
        $this->app->instance(MovieImportProcessLauncher::class, $launcher);
        $admin = User::factory()->create(['is_admin' => true]);

        $searchResponse = $this->actingAs($admin)->get(route('admin.library.movies.source-search', ['title' => 'The Equalizer']))
            ->assertOk()
            ->assertSee('A man protects a young girl from violent gangsters.')
            ->assertSee('data-movie-import-feedback', false)
            ->assertDontSee('QFilm');
        $this->assertSame(1, preg_match('/name="candidate"\s+value="([^"]+)"/', $searchResponse->getContent(), $matches));
        $candidate = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);

        $response = $this->actingAs($admin)->postJson(route('admin.library.movies.import'), [
            'candidate' => $candidate,
            'variant' => 0,
            'inline' => '1',
        ]);
        $response->assertAccepted()
            ->assertJsonPath('status', 'queued');

        $import = MovieImport::query()->firstOrFail();
        $this->assertSame($import->id, $response->json('import_id'));
        $this->assertSame('A man protects a young girl from violent gangsters.', $import->description);
        $this->assertSame('https://images.metahub.space/poster/small/tt0455944/img', $import->poster_url);
        $this->assertSame('QFilm', $import->source);
        $this->assertSame('2e4b1526d', $import->source_metadata['external_id']);
        $this->assertSame('tt0455944', $import->source_metadata['imdb_id']);
        $this->assertSame(['QFilm', 'Cinemeta'], $import->source_metadata['metadata_sources']);
    }

    public function test_qfilm_import_route_allows_normal_retries_without_the_old_ten_per_minute_limit(): void
    {
        $route = Route::getRoutes()->getByName('admin.library.movies.import');

        $this->assertNotNull($route);
        $this->assertContains('throttle:movie-import-store', $route->gatherMiddleware());
    }

    public function test_qfilm_quality_selection_starts_one_independent_import_with_only_stable_source_data(): void
    {
        $launcher = \Mockery::mock(MovieImportProcessLauncher::class);
        $launcher->shouldReceive('launch')->once()->andReturn(8172);
        $this->app->instance(MovieImportProcessLauncher::class, $launcher);
        $admin = User::factory()->create(['is_admin' => true]);
        $candidate = [
            'provider' => 'QFilm',
            'external_id' => '2e4b1526d',
            'title' => 'The Equalizer',
            'original_title' => 'The Equalizer',
            'year' => 2014,
            'type' => 'movie',
            'description' => 'Robert McCall protects a young woman.',
            'poster_url' => 'https://qfilm.tv/uploads/movies/2e4b1526d.webp',
            'genres' => ['Action', 'Crime'],
            'duration' => 'PT2H12M2S',
            'source_url' => 'https://qfilm.tv/movie/2e4b1526d',
            'search_query' => 'The Equalizer',
            'idempotency_key' => 'qfilm-equalizer-idempotency-test',
            'quality_options' => [[
                'quality' => '720p',
                'displayed_size' => '1.2 GB',
                'download_page_url' => 'https://qfilm.tv/download/movie/2e4b1526d',
            ]],
        ];
        $token = Crypt::encryptString(json_encode($candidate, JSON_THROW_ON_ERROR));

        $this->actingAs($admin)->post(route('admin.library.movies.source-select'), ['candidate' => $token])
            ->assertOk()->assertSee('720p · 1.2 GB')->assertSee('Open movie details')->assertDontSee('QFilm');
        $this->actingAs($admin)->post(route('admin.library.movies.import'), ['candidate' => $token, 'variant' => 0])
            ->assertRedirect(route('admin.library.movies.source-search', ['title' => 'The Equalizer']));
        $this->actingAs($admin)->post(route('admin.library.movies.import'), ['candidate' => $token, 'variant' => 0])
            ->assertRedirect(route('admin.library.movies.source-search', ['title' => 'The Equalizer']));

        $import = MovieImport::query()->firstOrFail();
        $this->assertSame(1, MovieImport::query()->count());
        $this->assertSame('QFilm', $import->source);
        $this->assertSame('The Equalizer (2014)', $import->title);
        $this->assertSame('2e4b1526d', $import->source_metadata['external_id']);
        $this->assertSame('720p', $import->source_metadata['selected_quality']);
        $this->assertSame('https://qfilm.tv/download/movie/2e4b1526d', $import->source_metadata['selected_download_page_url']);
        $this->assertSame('https://qfilm.tv/movie/2e4b1526d', $import->source_url);
        $this->assertStringNotContainsString('liiivideo.com', json_encode($import->source_metadata, JSON_THROW_ON_ERROR));
        $this->assertSame('queued', $import->fresh()->status);
        $this->assertNull($import->fresh()->process_id);
    }

    public function test_completed_orphaned_import_does_not_block_a_new_import(): void
    {
        $launcher = \Mockery::mock(MovieImportProcessLauncher::class);
        $launcher->shouldReceive('launch')->once()->andReturn(8172);
        $this->app->instance(MovieImportProcessLauncher::class, $launcher);
        $admin = User::factory()->create(['is_admin' => true]);
        MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'The Equalizer (2014)',
            'description' => 'An old completed import without a movie row.',
            'source' => 'QFilm',
            'source_url' => 'https://qfilm.tv/movie/old-equalizer-import',
            'status' => 'complete',
            'phase' => 'Complete',
            'idempotency_key' => 'qfilm-equalizer-orphaned-complete-test',
        ]);
        $candidate = [
            'provider' => 'QFilm',
            'external_id' => '2e4b1526d',
            'title' => 'The Equalizer',
            'original_title' => 'The Equalizer',
            'year' => 2014,
            'type' => 'movie',
            'source_url' => 'https://qfilm.tv/movie/2e4b1526d',
            'search_query' => 'The Equalizer',
            'idempotency_key' => 'qfilm-equalizer-reimport-after-delete-test',
            'quality_options' => [[
                'quality' => '720p',
                'download_page_url' => 'https://qfilm.tv/download/movie/2e4b1526d',
            ]],
        ];

        $this->actingAs($admin)
            ->post(route('admin.library.movies.import'), [
                'candidate' => Crypt::encryptString(json_encode($candidate, JSON_THROW_ON_ERROR)),
                'variant' => 0,
            ])
            ->assertRedirect(route('admin.library.movies.source-search', ['title' => 'The Equalizer']))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, MovieImport::query()->count());
        $this->assertDatabaseHas('movie_imports', [
            'idempotency_key' => 'qfilm-equalizer-reimport-after-delete-test',
            'status' => 'queued',
        ]);
    }

    public function test_movie_import_launch_failure_is_reported_and_saved_as_failed(): void
    {
        $launcher = \Mockery::mock(MovieImportProcessLauncher::class);
        $launcher->shouldReceive('launch')->once()->andThrow(new \RuntimeException('exec is unavailable'));
        $this->app->instance(MovieImportProcessLauncher::class, $launcher);
        $admin = User::factory()->create(['is_admin' => true]);
        $candidate = [
            'provider' => 'QFilm',
            'external_id' => '2e4b1526d',
            'title' => 'The Equalizer',
            'original_title' => 'The Equalizer',
            'year' => 2014,
            'type' => 'movie',
            'source_url' => 'https://qfilm.tv/movie/2e4b1526d',
            'search_query' => 'The Equalizer',
            'idempotency_key' => 'qfilm-equalizer-launch-failure-test',
            'quality_options' => [[
                'quality' => '720p',
                'download_page_url' => 'https://qfilm.tv/download/movie/2e4b1526d',
            ]],
        ];
        $token = Crypt::encryptString(json_encode($candidate, JSON_THROW_ON_ERROR));

        $this->actingAs($admin)
            ->post(route('admin.library.movies.import'), [
                'candidate' => $token,
                'variant' => 0,
                'inline' => '1',
            ])
            ->assertRedirect(route('admin.library.movies.source-search', ['title' => 'The Equalizer']))
            ->assertSessionHasErrors('import');

        $import = MovieImport::query()->sole();
        $this->assertSame('failed', $import->status);
        $this->assertNull($import->process_id);
    }

    public function test_qfilm_import_job_resolves_fresh_media_and_uses_existing_ffprobe_ffmpeg_pipeline(): void
    {
        Storage::fake('local');
        Process::preventStrayProcesses();
        $caFile = '/etc/ssl/certs/ca-certificates.crt';
        $this->assertFileExists($caFile);
        config([
            'services.ffmpeg_binary' => '/usr/bin/true',
            'services.ffprobe_binary' => '/usr/bin/true',
            'services.ffmpeg_ca_file' => $caFile,
        ]);
        $cdnHost = config('movie_imports.qfilm_media_hosts.0');
        Http::fake([
            'qfilm.tv/download/movie/2e4b1526d' => Http::response('<a href="https://liiivideo.com/dl/fresh720_h">720p 1.2 GB direct</a>', 200),
            'images.metahub.space/poster/small/tt0455944/img' => Http::response('poster-image-bytes', 200),
            'liiivideo.com/dl/fresh720_h' => Http::response('', 302, ['Location' => 'https://'.$cdnHost.'/media.mp4?fresh=secret']),
            $cdnHost.'/media.mp4*' => Http::response('', 206, [
                'Content-Type' => 'video/mp4',
                'Content-Range' => 'bytes 0-0/1313400520',
                'Content-Length' => '1',
                'Accept-Ranges' => 'bytes',
            ]),
        ]);
        Http::preventStrayRequests();
        Process::fake(function ($process) {
            $command = implode(' ', $process->command);
            if (str_contains($command, '-progress pipe:1')) {
                $outputPath = trim((string) $process->command[array_key_last($process->command)], '"');
                $handle = fopen($outputPath, 'wb');
                ftruncate($handle, 10_000_000);
                fclose($handle);

                return Process::result(output: "out_time_us=7923000000\ntotal_size=10000000\nprogress=end\n");
            }

            return Process::result(output: "7923\n");
        });

        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => 'The Equalizer (2014)',
            'description' => 'A former intelligence officer.',
            'source' => 'QFilm',
            'source_url' => 'https://qfilm.tv/movie/2e4b1526d',
            'poster_url' => 'https://images.metahub.space/poster/small/tt0455944/img',
            'status' => 'starting',
            'process_id' => getmypid(),
            'source_metadata' => [
                'external_id' => '2e4b1526d',
                'year' => 2014,
                'selected_quality' => '720p',
                'selected_download_page_url' => 'https://qfilm.tv/download/movie/2e4b1526d',
            ],
        ]);
        $writer = \Mockery::mock(MovieLibraryWriter::class);
        $writer->shouldReceive('store')->once()->andReturnUsing(function (string $path, string $filename, int $size, string $title, string $description, string $posterPath): array {
            return [
                'movie' => Movie::query()->create([
                    'title' => $title,
                    'description' => $description,
                    'filename' => $filename,
                    'disk_path' => $path,
                    'poster_path' => $posterPath,
                    'file_size_bytes' => $size,
                    'is_available' => true,
                ]),
                'poster' => ['path' => null, 'source' => null, 'error' => null, 'warning' => null],
            ];
        });
        $this->app->instance(MovieLibraryWriter::class, $writer);

        app()->call([new ImportMovie($import->id), 'handle']);

        $this->assertSame('complete', $import->fresh()->status, (string) $import->fresh()->error);
        $this->assertSame('QFilm', $import->fresh()->source_metadata['selected_provider']);
        $this->assertSame('720p', $import->fresh()->source_metadata['selected_quality']);
        $this->assertSame($cdnHost, $import->fresh()->source_metadata['selected_server']);
        $this->assertArrayNotHasKey('selected_media_url', $import->fresh()->source_metadata);
        $this->assertStringNotContainsString('fresh=secret', json_encode($import->fresh()->source_metadata, JSON_THROW_ON_ERROR));
        Http::assertSent(fn ($request): bool => $request->url() === 'https://images.metahub.space/poster/small/tt0455944/img');
        Process::assertRan(fn ($process): bool => in_array('-tls_verify', $process->command, true)
            && in_array('-ca_file', $process->command, true)
            && in_array($caFile, $process->command, true));
    }

    private function movieHtml(): string
    {
        return <<<'HTML'
<script type="application/ld+json">{"@type":"Movie","name":"The Equalizer","dateCreated":"2014","image":"https://qfilm.tv/uploads/movies/2e4b1526d.webp","genre":["Action","Crime"]}</script>
HTML;
    }
}
