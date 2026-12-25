<?php

namespace Tests\Feature;

use App\Jobs\ImportFilmohubSeries;
use App\Models\Episode;
use App\Models\Series;
use App\Models\SeriesImport;
use App\Models\User;
use App\Support\PrivatePosterManager;
use App\Support\SeriesImportProcessLauncher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SeriesImportWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_admins_can_queue_all_discovered_episodes_for_import(): void
    {
        Http::fake([
            'www.filmohub.com/api/search/stream*' => Http::response($this->seriesSearchEvent(), 200, [
                'Content-Type' => 'text/event-stream',
            ]),
            'www.filmohub.com/foreign/tv/sherlock' => Http::response($this->seriesPage(), 200),
        ]);
        Http::preventStrayRequests();
        $launcher = \Mockery::mock(SeriesImportProcessLauncher::class);
        $launcher->shouldReceive('launch')
            ->once()
            ->with(\Mockery::on(fn (SeriesImport $import): bool => $import->status === 'queued' && $import->total_episodes === 4))
            ->andReturn(8172);
        $this->app->instance(SeriesImportProcessLauncher::class, $launcher);
        $admin = User::factory()->create(['is_admin' => true]);

        $search = $this->actingAs($admin)->get(route('admin.library.series.import.search').'?query=Sherlock');
        $search->assertOk()->assertViewIs('admin.library.series-import-search-results');
        $candidate = $search->viewData('results')[0]['candidate_token'];

        $preview = $this->post(route('admin.library.series.import.preview'), ['candidate' => $candidate]);
        $preview->assertOk()->assertViewIs('admin.library.series-import-preview');
        $this->assertCount(4, $preview->viewData('catalog')['episodes']);
        $this->assertSame('en', $preview->viewData('catalog')['original_language']);

        $response = $this->post(route('admin.library.series.imports.store'), ['candidate' => $candidate]);

        $response->assertRedirect(route('admin.library.series.create'))
            ->assertSessionHas('status', 'Series import queued. Progress will update below.');
        $series = Series::query()->where('slug', 'sherlock')->firstOrFail();
        $import = SeriesImport::query()->sole();
        $this->assertSame('Sherlock', $series->title);
        $this->assertSame(2, $series->season_count);
        $this->assertSame(4, $import->total_episodes);
        $this->assertDatabaseCount('series_import_items', 4);
        $this->assertDatabaseHas('series_import_items', [
            'series_import_id' => $import->id,
            'season_number' => 2,
            'episode_number' => 1,
            'status' => 'queued',
        ]);
        $this->assertDatabaseHas('series_import_items', [
            'series_import_id' => $import->id,
            'season_number' => 2,
            'episode_number' => 2,
            'status' => 'queued',
        ]);
    }

    public function test_members_cannot_start_a_series_import(): void
    {
        Http::preventStrayRequests();
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->post(route('admin.library.series.imports.store'), [
                'candidate' => 'not-a-valid-token',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('series_imports', 0);
    }

    #[DataProvider('subtitleCases')]
    public function test_import_respects_original_language_when_handling_subtitles(
        string $originalLanguage,
        string $expectedSubtitleStatus,
        ?string $expectedSubtitlePath,
    ): void {
        Storage::fake('local');
        Process::preventStrayProcesses();
        config([
            'services.ffmpeg_binary' => '/usr/bin/true',
            'services.ffprobe_binary' => '/usr/bin/true',
            'services.ffmpeg_ca_file' => '/etc/ssl/certs/ca-certificates.crt',
            'services.subdl.api_key' => 'test-subdl-key',
        ]);
        $mediaUrl = 'https://s3.dlofwar.top/series/Sherlock.S01E01.720p.BluRay.SoftSub.mkv?token=fresh';
        $responses = [
            'www.filmohub.com/foreign/tv/sherlock' => Http::response($this->oneEpisodePage($mediaUrl), 200),
            's3.dlofwar.top/series/*' => Http::response('', 206, [
                'Content-Type' => 'video/x-matroska',
                'Content-Range' => 'bytes 0-0/800000000',
                'Content-Length' => '1',
                'Accept-Ranges' => 'bytes',
            ]),
        ];
        if ($originalLanguage !== 'ar') {
            $responses = [
                ...$responses,
                'api.subdl.com/api/v1/subtitles*' => Http::response(['subtitles' => [[
                    'language' => 'Arabic',
                    'season' => 1,
                    'episode' => 1,
                    'release_name' => 'Sherlock.S01E01.ar.srt',
                    'hi' => false,
                    'files' => [[
                        'file_name' => 'Sherlock.S01E01.ar.srt',
                        'url' => 'https://dl.subdl.com/subtitle/sherlock-s01e01',
                    ]],
                ]]], 200),
                'dl.subdl.com/subtitle/sherlock-s01e01' => Http::response(
                    "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n",
                    200,
                    ['Content-Type' => 'text/plain; charset=UTF-8'],
                ),
            ];
        }
        Http::fake($responses);
        Http::preventStrayRequests();

        $series = Series::factory()->create([
            'title' => 'Sherlock',
            'slug' => 'sherlock',
            'season_count' => 1,
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $import = SeriesImport::factory()->create([
            'user_id' => $admin->id,
            'series_id' => $series->id,
            'title' => 'Sherlock',
            'source_url' => 'https://www.filmohub.com/foreign/tv/sherlock',
            'status' => 'starting',
            'process_id' => getmypid(),
            'total_episodes' => 1,
            'source_metadata' => [
                'year' => 2010,
                'imdb_id' => 'tt1475582',
                'original_language' => $originalLanguage,
            ],
        ]);
        $item = $import->items()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'status' => 'queued',
        ]);
        $this->mock(PrivatePosterManager::class)
            ->shouldReceive('ensure')
            ->once()
            ->andReturn(['path' => null, 'source' => null, 'error' => null, 'warning' => null]);
        $ffmpegCommand = [];
        Process::fake(function ($process) use (&$ffmpegCommand) {
            $command = $process->command;
            $lastArgument = (string) $command[array_key_last($command)];
            if (in_array('-progress', $command, true)) {
                $ffmpegCommand = $command;
                $handle = fopen($lastArgument, 'wb');
                ftruncate($handle, 10_000_000);
                fclose($handle);

                return Process::result(output: "out_time_us=3600000000\ntotal_size=10000000\nprogress=end\n");
            }

            if (str_starts_with($lastArgument, 'https://')) {
                return Process::result(output: json_encode([
                    'format' => ['duration' => '3600'],
                    'streams' => [
                        ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'],
                        ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'tags' => ['language' => 'per']],
                        ['index' => 2, 'codec_type' => 'audio', 'codec_name' => 'aac', 'tags' => ['language' => 'eng']],
                        ['index' => 3, 'codec_type' => 'subtitle', 'codec_name' => 'ass'],
                    ],
                ], JSON_THROW_ON_ERROR));
            }

            return Process::result(output: json_encode([
                'format' => ['duration' => '3600'],
                'streams' => [
                    ['codec_type' => 'video', 'codec_name' => 'h264'],
                    ['codec_type' => 'audio', 'codec_name' => 'aac'],
                ],
            ], JSON_THROW_ON_ERROR));
        });

        app()->call([new ImportFilmohubSeries($import->id), 'handle']);

        $episode = Episode::query()->where('series_id', $series->id)->sole();
        $this->assertSame('complete', $import->fresh()->status);
        $this->assertSame('complete', $item->fresh()->status);
        $this->assertSame($expectedSubtitleStatus, $item->fresh()->subtitle_status);
        $this->assertSame('series/sherlock/Season 01/Sherlock.S01E01.720p.Filmohub.mp4', $episode->disk_path);
        $this->assertSame($expectedSubtitlePath === null ? null : 'ar', $episode->subtitle_language);
        $this->assertContains('-sn', $ffmpegCommand);
        $this->assertContains('0:2', $ffmpegCommand);
        Storage::disk('local')->assertExists($episode->disk_path);
        if ($expectedSubtitlePath === null) {
            $this->assertNull($episode->subtitle_path);
        } else {
            Storage::disk('local')->assertExists($episode->subtitle_path);
        }
        Http::assertSentCount($expectedSubtitlePath === null ? 2 : 4);
    }

    public static function subtitleCases(): array
    {
        return [
            'non-Arabic source downloads a matching Arabic subtitle' => ['en', 'attached', 'arabic-subtitle'],
            'Arabic source skips external subtitle lookup' => ['ar', 'skipped_arabic_source', null],
        ];
    }

    private function seriesSearchEvent(): string
    {
        return 'event: result'.PHP_EOL
            .'data: '.json_encode([
                'title' => [
                    'title' => 'Sherlock',
                    'mediaType' => 'tv',
                    'releaseYear' => 2010,
                    'originalLanguage' => 'en',
                    'tmdbId' => 19885,
                    'overview' => 'A consulting detective solves crimes.',
                    'genres' => ['Crime', 'Drama'],
                ],
                'source' => 'catalog',
            ], JSON_THROW_ON_ERROR).PHP_EOL
            .PHP_EOL.'event: done'.PHP_EOL.PHP_EOL;
    }

    private function seriesPage(): string
    {
        $seasonEpisodes = json_encode([
            [
                'label' => '720p · Persian Subtitles',
                'url' => 'https://s3.dlofwar.top/series/Sherlock.S02E01.720p.BluRay.SoftSub.mkv',
                'season' => 2,
                'episode' => 1,
            ],
            [
                'label' => '720p · Persian Subtitles',
                'url' => 'https://s4.avadl.top/series/Sherlock.S02E02.720p.BluRay.ShAaNiG.mkv',
                'season' => 2,
                'episode' => 2,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $flightPayload = json_encode([1, $seasonEpisodes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return '<html><body><h1>Sherlock</h1>'
            .$this->downloadLink('https://s3.dlofwar.top/series/Sherlock.S01E01.720p.BluRay.SoftSub.mkv')
            .$this->downloadLink('https://s3.dlofwar.top/series/Sherlock.S01E02.720p.BluRay.SoftSub.mkv')
            .'<script>self.__next_f.push('.$flightPayload.');</script></body></html>';
    }

    private function oneEpisodePage(string $mediaUrl): string
    {
        return '<html><body><h1>Sherlock</h1>'.$this->downloadLink($mediaUrl).'</body></html>';
    }

    private function downloadLink(string $mediaUrl): string
    {
        return '<a href="/api/cdn/go?url='.rawurlencode($mediaUrl).'">download</a>';
    }
}
