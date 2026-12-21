<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\Series;
use App\Support\EpisodePosterGenerator;
use App\Support\WebpImageValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class GeneratePostersTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_available_episodes_and_movies_receive_branded_posters(): void
    {
        Storage::fake('local');
        config(['services.ffmpeg_binary' => null]);
        $episodePath = 'friends/Season 05/Friends.S05E01.mp4';
        $moviePath = 'movies/Private.Movie.mp4';
        Storage::disk('local')->put($episodePath, 'video without cover metadata');
        Storage::disk('local')->put($moviePath, 'video without cover metadata');
        Series::query()->where('slug', 'friends')->firstOrFail()->episodes()->create([
            'season_number' => 5,
            'episode_number' => 1,
            'title' => 'The One with the Test',
            'filename' => basename($episodePath),
            'disk_path' => $episodePath,
            'is_available' => true,
        ]);
        Movie::query()->create([
            'title' => 'Private Movie',
            'description' => 'A private movie for the poster backfill test.',
            'filename' => basename($moviePath),
            'disk_path' => $moviePath,
            'poster_path' => 'movies/Private.Movie.poster.webp',
            'file_size_bytes' => 10,
            'is_available' => true,
        ]);
        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->twice()
            ->with('ffmpeg')
            ->andReturn(null);

        $this->artisan('friends:generate-posters')
            ->expectsOutputToContain(
                'Generated 2 new poster(s) (0 embedded, 0 video frame, 2 branded); reused 0 existing poster(s).',
            )
            ->assertExitCode(0);

        $posterPaths = [
            'friends/Season 05/Friends.S05E01.poster.webp',
            'movies/Private.Movie.poster.webp',
        ];

        foreach ($posterPaths as $posterPath) {
            $poster = Storage::disk('local')->get($posterPath);
            self::assertTrue(WebpImageValidator::isValidContents($poster));
            $imageInfo = getimagesizefromstring($poster);
            self::assertIsArray($imageInfo);
            self::assertSame(1280, $imageInfo[0]);
            self::assertSame(720, $imageInfo[1]);
        }
    }

    public function test_available_episodes_without_a_video_file_receive_branded_posters(): void
    {
        Storage::fake('local');
        $episodePath = 'friends/Season 06/9429E904_Friends.S06E18.720p.NF.WEB-DL.mp4';
        Series::query()->where('slug', 'friends')->firstOrFail()->episodes()->create([
            'season_number' => 6,
            'episode_number' => 18,
            'title' => 'The One with the Missing File',
            'filename' => basename($episodePath),
            'disk_path' => $episodePath,
            'is_available' => true,
        ]);
        $this->mock(ExecutableFinder::class)
            ->shouldNotReceive('find');

        $this->artisan('friends:generate-posters')
            ->expectsOutputToContain(
                'Poster note for 9429E904_Friends.S06E18.720p.NF.WEB-DL.mp4: The private video file is missing or unreadable; a branded fallback poster was generated.',
            )
            ->expectsOutputToContain(
                'Generated 1 new poster(s) (0 embedded, 0 video frame, 1 branded); reused 0 existing poster(s).',
            )
            ->assertExitCode(0);

        $posterPath = 'friends/Season 06/9429E904_Friends.S06E18.720p.NF.WEB-DL.poster.webp';
        Storage::disk('local')->assertExists($posterPath);
        self::assertTrue(WebpImageValidator::isValidContents(Storage::disk('local')->get($posterPath)));
    }

    public function test_force_regeneration_refreshes_existing_posters_when_ffmpeg_is_configured(): void
    {
        Storage::fake('local');
        $episodePath = 'friends/Season 05/Friends.S05E01.mp4';
        $posterPath = 'friends/Season 05/Friends.S05E01.poster.webp';
        $existingPoster = File::get(public_path('images/hero/central-perk-cafe.webp'));
        $refreshedPoster = File::get(public_path('images/hero/central-perk-living-room.webp'));
        Storage::disk('local')->put($episodePath, 'video without cover metadata');
        Storage::disk('local')->put($posterPath, $existingPoster);
        Series::query()->where('slug', 'friends')->firstOrFail()->episodes()->create([
            'season_number' => 5,
            'episode_number' => 1,
            'title' => 'The One with the Existing Poster',
            'filename' => basename($episodePath),
            'disk_path' => $episodePath,
            'is_available' => true,
        ]);
        config(['services.ffmpeg_binary' => PHP_BINARY]);
        $this->mock(ExecutableFinder::class)
            ->shouldNotReceive('find');
        $this->mock(EpisodePosterGenerator::class)
            ->shouldReceive('generate')
            ->once()
            ->with(PHP_BINARY, Mockery::type('string'), Mockery::type('string'), true, false)
            ->andReturnUsing(function (string $binary, string $videoPath, string $posterAbsolutePath, bool $overwrite, bool $portrait) use ($episodePath, $refreshedPoster): ?string {
                self::assertSame(PHP_BINARY, $binary);
                self::assertSame(Storage::disk('local')->path($episodePath), $videoPath);

                return file_put_contents($posterAbsolutePath, $refreshedPoster) === false
                    ? 'Unable to write the refreshed poster.'
                    : null;
            });

        $this->artisan('friends:generate-posters', ['--force' => true])
            ->expectsOutputToContain(
                'Generated 1 new poster(s) (0 embedded, 1 video frame, 0 branded); reused 0 existing poster(s).',
            )
            ->assertExitCode(0);

        self::assertSame($refreshedPoster, Storage::disk('local')->get($posterPath));
    }

    public function test_force_regeneration_replaces_existing_posters_with_a_branded_poster_when_ffmpeg_is_unavailable(): void
    {
        Storage::fake('local');
        $episodePath = 'friends/Season 05/Friends.S05E01.mp4';
        $posterPath = 'friends/Season 05/Friends.S05E01.poster.webp';
        $existingPoster = File::get(public_path('images/hero/central-perk-cafe.webp'));
        Storage::disk('local')->put($episodePath, 'video without cover metadata');
        Storage::disk('local')->put($posterPath, $existingPoster);
        Series::query()->where('slug', 'friends')->firstOrFail()->episodes()->create([
            'season_number' => 5,
            'episode_number' => 1,
            'title' => 'The One with the Existing Poster',
            'filename' => basename($episodePath),
            'disk_path' => $episodePath,
            'is_available' => true,
        ]);
        config(['services.ffmpeg_binary' => null]);
        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->once()
            ->with('ffmpeg')
            ->andReturn(null);
        $this->mock(EpisodePosterGenerator::class)
            ->shouldNotReceive('generate');

        $this->artisan('friends:generate-posters', ['--force' => true])
            ->expectsOutputToContain(
                'Generated 1 new poster(s) (0 embedded, 0 video frame, 1 branded); reused 0 existing poster(s).',
            )
            ->assertExitCode(0);

        self::assertTrue(WebpImageValidator::isValidContents(Storage::disk('local')->get($posterPath)));
    }
}
