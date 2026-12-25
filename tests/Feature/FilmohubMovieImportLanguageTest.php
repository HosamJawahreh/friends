<?php

namespace Tests\Feature;

use App\Jobs\ImportMovie;
use App\Models\Movie;
use App\Models\MovieImport;
use App\Models\User;
use App\Support\FilmohubMovieProvider;
use App\Support\FilmohubSubtitleProvider;
use App\Support\MovieImportProcessLauncher;
use App\Support\MovieLibraryWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FilmohubMovieImportLanguageTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('filmLanguageCases')]
    public function test_filmohub_movie_automatically_uses_the_appropriate_subtitle_workflow(
        string $originalLanguage,
        string $expectedSubtitleStatus,
    ): void {
        Storage::fake('local');
        Process::preventStrayProcesses();
        config([
            'movie_imports.providers.qfilm_enabled' => false,
            'movie_imports.providers.akwam_enabled' => false,
            'movie_imports.providers.filmohub_enabled' => true,
            'services.ffmpeg_binary' => '/usr/bin/true',
            'services.ffprobe_binary' => '/usr/bin/true',
            'services.ffmpeg_ca_file' => '/etc/ssl/certs/ca-certificates.crt',
        ]);
        Http::preventStrayRequests();

        $filmohub = \Mockery::mock(FilmohubMovieProvider::class);
        $filmohub->shouldReceive('providerId')->andReturn('Filmohub');
        $filmohub->shouldReceive('search')->once()->with('The Blue Caftan')->andReturn([[
            'provider' => 'Filmohub',
            'external_id' => '898673',
            'title' => 'The Blue Caftan',
            'original_title' => 'The Blue Caftan',
            'year' => 2022,
            'type' => 'movie',
            'description' => 'A family story.',
            'poster_url' => null,
            'genres' => ['Drama'],
            'source_url' => 'https://www.filmohub.com/foreign/movie/the-blue-caftan',
            'original_language' => $originalLanguage,
            'quality_options' => [[
                'quality' => '720p',
                'displayed_size' => '',
                'download_page_url' => 'https://www.filmohub.com/foreign/movie/the-blue-caftan',
            ]],
        ]]);
        $filmohub->shouldReceive('resolveDownload')->once()->andReturn([
            'provider' => 'Filmohub',
            'url' => 'https://s1.dlofwar.top/the-blue-caftan.mp4',
            'referer' => 'https://www.filmohub.com/foreign/movie/the-blue-caftan',
            'quality' => '720p',
            'filename' => 'The.Blue.Caftan.720p.SoftSub.mp4',
            'content_length' => 10000000,
        ]);
        $this->app->instance(FilmohubMovieProvider::class, $filmohub);

        $filmohubSubtitles = \Mockery::mock(FilmohubSubtitleProvider::class);
        if ($expectedSubtitleStatus === 'attached') {
            $filmohubSubtitles->shouldReceive('downloadBestMatch')
                ->once()
                ->andReturnUsing(function (
                    string $title,
                    ?int $year,
                    ?string $imdbId,
                    ?int $seasonNumber,
                    ?int $episodeNumber,
                    string $targetPath,
                    ?string $releaseName = null,
                ): array {
                    $subtitlePath = $targetPath.'.ar.srt';
                    Storage::disk('local')->put(
                        $subtitlePath,
                        "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
                    );

                    return ['path' => $subtitlePath, 'status' => 'attached'];
                });
        } else {
            $filmohubSubtitles->shouldReceive('downloadBestMatch')
                ->once()
                ->andReturn(['path' => null, 'status' => 'no_match']);
        }
        $this->app->instance(FilmohubSubtitleProvider::class, $filmohubSubtitles);
        $launcher = \Mockery::mock(MovieImportProcessLauncher::class);
        $launcher->shouldReceive('launch')->once()->andReturn(8172);
        $this->app->instance(MovieImportProcessLauncher::class, $launcher);

        Process::fake(function ($process) {
            $command = $process->command;
            if (in_array('-progress', $command, true)) {
                $outputPath = trim((string) $command[array_key_last($command)], '"');
                $handle = fopen($outputPath, 'wb');
                ftruncate($handle, 10_000_000);
                fclose($handle);

                return Process::result(output: "out_time_us=3600000000\ntotal_size=10000000\nprogress=end\n");
            }

            return Process::result(output: "5760\n");
        });
        $writer = \Mockery::mock(MovieLibraryWriter::class);
        $writer->shouldReceive('store')->once()->andReturnUsing(function (
            string $path,
            string $filename,
            int $size,
            string $title,
            string $description,
            string $posterPath,
        ): array {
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
        $search = $this->actingAs($admin)->get(route('admin.library.movies.source-search', [
            'title' => 'The Blue Caftan',
        ]))->assertOk();
        $this->assertSame(1, preg_match('/name="candidate"\s+value="([^"]+)"/', $search->getContent(), $matches));
        $candidate = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
        $this->post(route('admin.library.movies.import'), [
            'candidate' => $candidate,
            'variant' => 0,
        ])->assertRedirect();

        $import = MovieImport::query()->sole();
        $this->assertSame($originalLanguage, $import->source_metadata['original_language']);
        $this->assertSame(
            $originalLanguage,
            $import->source_metadata['download_candidates'][0]['original_language'],
        );
        $import->update(['status' => 'starting', 'process_id' => getmypid()]);

        app()->call([new ImportMovie($import->id), 'handle']);

        $movie = Movie::query()->sole();
        $this->assertSame('complete', $import->fresh()->status, (string) $import->fresh()->error);
        $this->assertSame($expectedSubtitleStatus, $movie->source_metadata['subtitle_status']);
        if ($expectedSubtitleStatus === 'attached') {
            $this->assertSame('ar', $movie->subtitle_language);
            $this->assertSame('movies/Movie.Import.'.$import->id.'.ar.srt', $movie->subtitle_path);
            Storage::disk('local')->assertExists($movie->subtitle_path);
        } else {
            $this->assertNull($movie->subtitle_path);
            $this->assertNull($movie->subtitle_language);
        }
        if ($expectedSubtitleStatus === 'no_match') {
            $this->assertArrayHasKey('subtitle_auto_retry_after', $movie->source_metadata);
        } else {
            $this->assertArrayNotHasKey('subtitle_auto_retry_after', $movie->source_metadata);
        }
    }

    public static function filmLanguageCases(): array
    {
        return [
            'arabic Filmohub source still downloads an Arabic subtitle' => ['ar', 'attached'],
            'non-arabic source uses automatic subtitle lookup' => ['en', 'no_match'],
        ];
    }
}
