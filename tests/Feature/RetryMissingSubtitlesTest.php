<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\Series;
use App\Models\SeriesImport;
use App\Models\SeriesImportItem;
use App\Support\FilmohubSubtitleProvider;
use App\Support\SeriesImportProcessLauncher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class RetryMissingSubtitlesTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_john_q_movie_gets_a_subtitle_after_its_retry_is_due(): void
    {
        $this->travelTo('2026-01-01 07:00:00');
        Storage::fake('local');
        Http::preventStrayRequests();
        $movie = $this->createJohnQMovie([
            'subtitle_status' => 'no_match',
            'subtitle_auto_retry_after' => '2026-01-01T06:00:00+00:00',
        ]);
        $temporaryPath = 'movies/.subtitle-retries/movie-'.$movie->getKey().'.ar.srt';
        Storage::disk('local')->put($temporaryPath, "1\n00:00:01,000 --> 00:00:02,000\nمرحبا\n");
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
                'John.Q.2002.1080p.mp4',
                false,
            )
            ->andReturn(['path' => $temporaryPath, 'status' => 'attached', 'metadata' => ['provider' => 'Subf2m']]);
        $this->app->instance(FilmohubSubtitleProvider::class, $subtitles);

        $this->artisan('friends:retry-missing-subtitles')->assertSuccessful();

        $movie->refresh();
        $this->assertSame('movies/John.Q.ar.srt', $movie->subtitle_path);
        $this->assertSame('ar', $movie->subtitle_language);
        $this->assertSame('attached', $movie->source_metadata['subtitle_status']);
        $this->assertTrue($movie->source_metadata['subtitle_auto_retry_attempted']);
        $this->assertSame('Subf2m', $movie->source_metadata['subtitle_metadata']['provider']);
        Storage::disk('local')->assertExists($movie->subtitle_path);
        Storage::disk('local')->assertMissing($temporaryPath);
    }

    public function test_existing_missing_subtitles_are_scheduled_once_after_the_cache_window(): void
    {
        $this->travelTo('2026-01-01 00:00:00');
        Storage::fake('local');
        Http::preventStrayRequests();
        $movie = $this->createJohnQMovie(['subtitle_status' => 'unavailable']);
        $subtitles = \Mockery::mock(FilmohubSubtitleProvider::class);
        $subtitles->shouldNotReceive('downloadBestMatch');
        $this->app->instance(FilmohubSubtitleProvider::class, $subtitles);

        $this->artisan('friends:retry-missing-subtitles')->assertSuccessful();

        $this->assertSame(
            '2026-01-01T06:00:00+00:00',
            $movie->fresh()->source_metadata['subtitle_auto_retry_after'],
        );

        $this->artisan('friends:retry-missing-subtitles')->assertSuccessful();

        $this->assertSame(
            '2026-01-01T06:00:00+00:00',
            $movie->fresh()->source_metadata['subtitle_auto_retry_after'],
        );
    }

    public function test_due_series_subtitle_retries_are_queued_without_redownloading_episodes(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        $state = $this->createMissingSubtitleEpisode('2026-01-01T00:00:00+00:00');
        $launcher = \Mockery::mock(SeriesImportProcessLauncher::class);
        $launcher->shouldReceive('launch')
            ->once()
            ->with(\Mockery::on(fn (SeriesImport $import): bool => $import->status === 'queued'))
            ->andReturn(8172);
        $subtitles = \Mockery::mock(FilmohubSubtitleProvider::class);
        $subtitles->shouldNotReceive('downloadBestMatch');
        $this->app->instance(SeriesImportProcessLauncher::class, $launcher);
        $this->app->instance(FilmohubSubtitleProvider::class, $subtitles);

        $this->artisan('friends:retry-missing-subtitles')->assertSuccessful();

        $this->assertSame('queued', $state['import']->fresh()->status);
        $this->assertSame('queued', $state['item']->fresh()->status);
        $this->assertTrue($state['item']->fresh()->source_metadata['subtitle_only_retry']);
        $this->assertTrue($state['item']->fresh()->source_metadata['subtitle_auto_retry_in_progress']);
        $this->assertArrayNotHasKey('subtitle_auto_retry_after', $state['item']->fresh()->source_metadata);
        Storage::disk('local')->assertExists($state['episode']->disk_path);
    }

    public function test_series_status_is_restored_if_automatic_retry_cannot_start(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        $state = $this->createMissingSubtitleEpisode('2026-01-01T00:00:00+00:00');
        $launcher = \Mockery::mock(SeriesImportProcessLauncher::class);
        $launcher->shouldReceive('launch')->once()->andThrow(new RuntimeException('Process unavailable.'));
        $subtitles = \Mockery::mock(FilmohubSubtitleProvider::class);
        $subtitles->shouldNotReceive('downloadBestMatch');
        $this->app->instance(SeriesImportProcessLauncher::class, $launcher);
        $this->app->instance(FilmohubSubtitleProvider::class, $subtitles);

        $this->artisan('friends:retry-missing-subtitles')->assertFailed();

        $this->assertSame('complete', $state['import']->fresh()->status);
        $this->assertSame('complete', $state['item']->fresh()->status);
        $this->assertSame('no_match', $state['item']->fresh()->subtitle_status);
        $this->assertSame('2026-01-01T00:00:00+00:00', $state['item']->fresh()->source_metadata['subtitle_auto_retry_after']);
        Storage::disk('local')->assertExists($state['episode']->disk_path);
    }

    /**
     * @param  array<string, mixed>  $sourceMetadata
     */
    private function createJohnQMovie(array $sourceMetadata): Movie
    {
        $path = 'movies/John.Q.mp4';
        Storage::disk('local')->put($path, 'existing movie');

        return Movie::query()->create([
            'title' => 'John Q (2002)',
            'description' => 'A father fights for his son.',
            'filename' => 'John.Q.mp4',
            'disk_path' => $path,
            'poster_path' => null,
            'file_size_bytes' => 100,
            'is_available' => true,
            'source_metadata' => [
                'original_title' => 'John Q',
                'year' => 2002,
                'imdb_id' => 'tt0251160',
                'selected_filename' => 'John.Q.2002.1080p.mp4',
                ...$sourceMetadata,
            ],
        ]);
    }

    /**
     * @return array{import: SeriesImport, item: SeriesImportItem, episode: Episode}
     */
    private function createMissingSubtitleEpisode(string $retryAfter): array
    {
        $series = Series::factory()->create([
            'title' => 'Sherlock',
            'slug' => 'sherlock',
        ]);
        $import = SeriesImport::factory()->create([
            'series_id' => $series->getKey(),
            'status' => 'complete',
            'completed_episodes' => 1,
            'total_episodes' => 1,
            'source_metadata' => [
                'year' => 2010,
                'imdb_id' => 'tt1475582',
                'original_language' => 'en',
            ],
        ]);
        $diskPath = 'series/sherlock/Season 01/Sherlock.S01E01.720p.Filmohub.mp4';
        Storage::disk('local')->put($diskPath, 'existing episode');
        $episode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'filename' => basename($diskPath),
            'disk_path' => $diskPath,
            'is_available' => true,
        ]);
        $item = $import->items()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'status' => 'complete',
            'phase' => 'Complete',
            'progress_percent' => 100,
            'subtitle_status' => 'no_match',
            'source_metadata' => [
                'subtitle_auto_retry_after' => $retryAfter,
            ],
        ]);

        return compact('import', 'item', 'episode');
    }
}
