<?php

namespace Tests\Feature;

use App\Jobs\ImportMovie;
use App\Models\Movie;
use App\Models\MovieImport;
use App\Models\User;
use App\Support\MovieImportProcessLauncher;
use App\Support\MovieLibraryWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AkwamImportWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const MEDIA_HOST = 'aflm-srv1-lkf.cdnz.quest';

    public function test_unified_search_merges_qfilm_and_akwam_results_and_starts_an_akwam_import(): void
    {
        config(['movie_imports.providers.qfilm_enabled' => true, 'movie_imports.providers.akwam_enabled' => true]);
        Http::fake([
            'qfilm.tv/browse.php*' => Http::response('<a class="title-card" href="/movie/2e4b1526d">12 Angry Men 1957</a>', 200),
            'qfilm.tv/movie/2e4b1526d' => Http::response($this->qfilmMovieHtml(), 200),
            'qfilm.tv/download/movie/2e4b1526d' => Http::response('<a href="https://liiivideo.com/dl/real720_h">720p 1.2 GB direct</a>', 200),
            'as.akwam.tube/?*' => Http::response($this->akwamSearchHtml(), 200),
            'as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/' => Http::response($this->akwamDetailHtml(), 200),
            'as.akwam.tube/embed/15227/' => Http::response($this->akwamEmbedHtml(), 200),
            'w.aflamy.pro/albaplayer/12-angry-men-1957' => Http::response($this->akwamAlbaPlayerHtml(), 200),
            'mp4plus.cyou/embed-m9hv8jz8rse7.html' => Http::response($this->akwamMp4PlayerHtml(), 200),
            'v3-cinemeta.strem.io/catalog/movie/top/*' => Http::response(['metas' => []], 200),
        ]);
        Http::preventStrayRequests();
        $launcher = \Mockery::mock(MovieImportProcessLauncher::class);
        $launcher->shouldReceive('launch')->once()->andReturn(8172);
        $this->app->instance(MovieImportProcessLauncher::class, $launcher);
        $admin = User::factory()->create(['is_admin' => true]);

        $searchResponse = $this->actingAs($admin)->get(route('admin.library.movies.source-search', [
            'title' => '12 Angry Men',
        ]))->assertOk()
            ->assertSee('12 Angry Men 1957')
            ->assertSee('720p')
            ->assertSee('480p')
            ->assertDontSee('QFilm')
            ->assertDontSee('Akwam');

        $this->assertSame(1, preg_match('/name="candidate"\s+value="([^"]+)"/', $searchResponse->getContent(), $matches));
        $candidate = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);

        $this->actingAs($admin)->post(route('admin.library.movies.import'), [
            'candidate' => $candidate,
            'variant' => 1,
        ])->assertRedirect(route('admin.library.movies.source-search', ['title' => '12 Angry Men']));

        $import = MovieImport::query()->firstOrFail();
        $this->assertSame('Akwam', $import->source);
        $this->assertSame('480p', $import->source_metadata['selected_quality']);
        $this->assertSame('Akwam', $import->source_metadata['selected_provider']);
        $this->assertSame(
            'https://as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/',
            $import->source_url,
        );
        $this->assertSame(
            'https://mp4plus.cyou/embed-m9hv8jz8rse7.html',
            $import->source_metadata['download_candidates'][0]['download_page_url'],
        );
    }

    public function test_import_falls_back_to_akwam_and_attaches_the_best_matching_arabic_subtitle(): void
    {
        Storage::fake('local');
        Process::preventStrayProcesses();
        $caFile = '/etc/ssl/certs/ca-certificates.crt';
        $this->assertFileExists($caFile);
        config([
            'movie_imports.providers.qfilm_enabled' => true,
            'movie_imports.providers.akwam_enabled' => true,
            'services.ffmpeg_binary' => '/usr/bin/true',
            'services.ffprobe_binary' => '/usr/bin/true',
            'services.ffmpeg_ca_file' => $caFile,
            'services.subdl.api_key' => 'test-subdl-key',
            'services.subsource.api_key' => 'test-subsource-key',
            'services.subsource.base_url' => 'https://api.subsource.net/api/v1',
        ]);
        Http::fake([
            'api.subsource.net/api/v1/movies/search*' => Http::response(['error' => 'temporarily unavailable'], 503),
            'qfilm.tv/download/movie/2e4b1526d' => Http::response('<a href="https://liiivideo.com/dl/fail480_h">480p direct</a>', 200),
            'liiivideo.com/dl/fail480_h' => Http::response('', 404),
            'mp4plus.cyou/embed-m9hv8jz8rse7.html' => Http::response($this->akwamMp4PlayerHtml(), 200),
            self::MEDIA_HOST.'/media-480p.mp4' => Http::response('', 206, [
                'Content-Type' => 'video/mp4',
                'Content-Range' => 'bytes 0-0/484834318',
                'Content-Length' => '1',
                'Accept-Ranges' => 'bytes',
            ]),
            'api.subdl.com/api/v1/subtitles*' => Http::response(['subtitles' => [[
                'language' => 'Arabic',
                'release_name' => '12.Angry.Men.1957.ar.srt',
                'hi' => false,
                'files' => [[
                    'file_name' => '12.Angry.Men.1957.ar.srt',
                    'url' => 'https://dl.subdl.com/subtitle/12/angry-men',
                ]],
            ]]], 200),
            'dl.subdl.com/subtitle/12/angry-men' => Http::response(
                "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
                200,
                ['Content-Type' => 'text/plain; charset=UTF-8'],
            ),
        ]);
        Http::preventStrayRequests();
        Process::fake(function ($process) {
            $command = implode(' ', $process->command);
            if (str_contains($command, '-progress pipe:1')) {
                $outputPath = trim((string) $process->command[array_key_last($process->command)], '"');
                $handle = fopen($outputPath, 'wb');
                ftruncate($handle, 10_000_000);
                fclose($handle);

                return Process::result(output: "out_time_us=5760000000\ntotal_size=10000000\nprogress=end\n");
            }

            return Process::result(output: "5760\n");
        });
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
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => '12 Angry Men (1957)',
            'description' => 'A jury deliberates.',
            'source' => 'QFilm',
            'source_url' => 'https://qfilm.tv/movie/2e4b1526d',
            'status' => 'starting',
            'process_id' => getmypid(),
            'source_metadata' => [
                'provider' => 'QFilm',
                'selected_quality' => '720p',
                'imdb_id' => 'tt0050083',
                'selected_download_page_url' => 'https://qfilm.tv/download/movie/2e4b1526d',
                'download_candidates' => [
                    [
                        'provider' => 'QFilm',
                        'source_url' => 'https://qfilm.tv/movie/2e4b1526d',
                        'download_page_url' => 'https://qfilm.tv/download/movie/2e4b1526d',
                        'quality' => '720p',
                    ],
                    [
                        'provider' => 'Akwam',
                        'source_url' => 'https://as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/',
                        'download_page_url' => 'https://mp4plus.cyou/embed-m9hv8jz8rse7.html',
                        'quality' => '480p',
                    ],
                ],
            ],
        ]);

        app()->call([new ImportMovie($import->id), 'handle']);

        $this->assertSame('complete', $import->fresh()->status, (string) $import->fresh()->error);
        $this->assertSame('Akwam', $import->fresh()->source);
        $this->assertSame('Akwam', $import->fresh()->source_metadata['selected_provider']);
        $this->assertSame('480p', $import->fresh()->source_metadata['selected_quality']);
        $this->assertSame(self::MEDIA_HOST, $import->fresh()->source_metadata['selected_server']);
        $movie = Movie::query()->sole();
        $this->assertSame('ar', $movie->subtitle_language, json_encode($movie->source_metadata));
        $this->assertSame('attached', $movie->source_metadata['subtitle_status'], json_encode($movie->source_metadata));
        $this->assertSame('SubDL', $movie->source_metadata['subtitle_metadata']['provider']);
        Storage::disk('local')->assertExists($movie->subtitle_path);
        Http::assertSent(fn (Request $request): bool => str_starts_with(
            $request->url(),
            'https://api.subsource.net/api/v1/movies/search',
        ));
    }

    public function test_failed_akwam_import_can_be_retried_by_the_provider_neutral_status_controller(): void
    {
        config(['movie_imports.providers.akwam_enabled' => true]);
        $launcher = \Mockery::mock(MovieImportProcessLauncher::class);
        $launcher->shouldReceive('launch')->once()->with(\Mockery::on(fn (MovieImport $import): bool => $import->source === 'Akwam' && $import->status === 'queued'))
            ->andReturn(8172);
        $this->app->instance(MovieImportProcessLauncher::class, $launcher);
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => '12 Angry Men (1957)',
            'source' => 'Akwam',
            'source_url' => 'https://as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/',
            'status' => 'failed',
            'phase' => 'Failed',
            'source_metadata' => [
                'selected_quality' => '480p',
                'selected_download_page_url' => 'https://mp4plus.cyou/embed-m9hv8jz8rse7.html',
            ],
        ]);

        $this->actingAs($admin)->postJson(route('admin.library.movies.imports.start', $import))
            ->assertAccepted()->assertJsonPath('status', 'queued')->assertJsonPath('import_id', $import->id);

        $this->assertSame('queued', $import->fresh()->status);
        $this->assertNull($import->fresh()->process_id);
    }

    public function test_status_refresh_marks_a_missing_akwam_process_as_failed_and_retryable(): void
    {
        config(['movie_imports.providers.akwam_enabled' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        $import = MovieImport::query()->create([
            'user_id' => $admin->id,
            'title' => '12 Angry Men (1957)',
            'source' => 'Akwam',
            'source_url' => 'https://as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/',
            'status' => 'running',
            'phase' => 'Downloading',
            'process_id' => 2_000_000_000,
            'source_metadata' => ['selected_quality' => '480p'],
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.library.movies.imports.status'))
            ->assertOk();

        $this->assertSame('failed', $import->fresh()->status);
        $this->assertNull($import->fresh()->process_id);
        $this->assertStringContainsString('exited unexpectedly', $import->fresh()->error);
        $this->assertTrue(collect($response->json('imports'))->firstWhere('id', $import->id)['can_start']);
    }

    private function qfilmMovieHtml(): string
    {
        return <<<'HTML'
<script type="application/ld+json">{"@type":"Movie","name":"12 Angry Men 1957","dateCreated":"1957","description":"A jury deliberates.","image":"https://qfilm.tv/uploads/movies/12-angry-men.webp"}</script>
HTML;
    }

    private function akwamSearchHtml(): string
    {
        return <<<'HTML'
<li class="video-grid">
  <div class="thumb"><a href="https://as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/"><div class="duration">01:35:24</div></a></div>
  <div class="data"><h2 class="title lineclamp"><a href="https://as.akwam.tube/ar/video/watch-12-angry-men-1957-translated-online-akoam-15227/">مشاهدة فيلم 12 Angry Men 1957 مترجم</a></h2></div>
</li>
HTML;
    }

    private function akwamDetailHtml(): string
    {
        return <<<'HTML'
<meta property="og:title" content="مشاهدة فيلم 12 Angry Men 1957 مترجم – اكوام">
<meta property="og:image" content="https://as.akwam.tube/wp-content/uploads/2022/04/12-Angry-Men-1957.jpg">
<meta property="og:video:url" content="https://as.akwam.tube/embed/15227/">
<meta name="description" content="افضل موقع لمشاهدة الافلام المترجمة">
HTML;
    }

    private function akwamEmbedHtml(): string
    {
        return '<iframe src="https://w.aflamy.pro/albaplayer/12-angry-men-1957"></iframe>';
    }

    private function akwamAlbaPlayerHtml(): string
    {
        return '<iframe src="https://mp4plus.cyou/embed-m9hv8jz8rse7.html"></iframe>';
    }

    private function akwamMp4PlayerHtml(): string
    {
        return <<<'HTML'
<script>
jwplayer("vplayer").setup({
  sources: [
    {file:"https://aflm-srv1-lkf.cdnz.quest/media-480p.mp4",label:"480p"},
    {file:"https://aflm-srv1-lkf.cdnz.quest/media-320p.mp4",label:"320p"}
  ]
});
</script>
HTML;
    }
}
