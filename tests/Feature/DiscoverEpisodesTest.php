<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Series;
use App\Support\EpisodePosterGenerator;
use App\Support\WebpImageValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class DiscoverEpisodesTest extends TestCase
{
    use RefreshDatabase;

    public function test_discovery_reuses_existing_posters_extracts_embedded_art_and_generates_missing_frames(): void
    {
        Storage::fake('local');
        $embeddedCover = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC', true);
        $corruptCover = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l0cAAAAASUVORK5CYII=', true);
        $frameCover = base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEAAUAmJaQAA3AA/v89WAAAAA==', true);
        $existingCover = $frameCover;
        $firstVideoPath = 'friends/Season 05/Friends.S05E01.720p.NF.WEB-DL.mp4';
        $firstPosterPath = 'friends/Season 05/Friends.S05E01.720p.NF.WEB-DL.poster.webp';
        $secondVideoPath = 'friends/Season 05/Friends.S05E02.720p.NF.WEB-DL.mp4';
        $secondPosterPath = 'friends/Season 05/Friends.S05E02.720p.NF.WEB-DL.poster.webp';
        $thirdVideoPath = 'friends/Season 05/Friends.S05E03.720p.NF.WEB-DL.mp4';
        $thirdPosterPath = 'friends/Season 05/Friends.S05E03.720p.NF.WEB-DL.poster.webp';
        $fourthVideoPath = 'friends/Season 05/Friends.S05E04.720p.NF.WEB-DL.mp4';
        $fourthPosterPath = 'friends/Season 05/Friends.S05E04.720p.NF.WEB-DL.poster.webp';
        Storage::disk('local')->put($firstVideoPath, 'video without cover metadata');
        Storage::disk('local')->put($firstPosterPath, $existingCover);
        Storage::disk('local')->put($secondVideoPath, $this->mp4WithCover($embeddedCover));
        Storage::disk('local')->put($thirdVideoPath, 'video without cover metadata');
        Storage::disk('local')->put($fourthVideoPath, $this->mp4WithCover($corruptCover));

        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->twice()
            ->with('ffmpeg')
            ->andReturn('/fake/ffmpeg');
        $this->mock(EpisodePosterGenerator::class)
            ->shouldReceive('generate')
            ->twice()
            ->withArgs(function (string $binary, string $videoPath, string $posterPath, bool $overwrite, bool $portrait) use (
                $thirdVideoPath,
                $fourthVideoPath,
                $thirdPosterPath,
                $fourthPosterPath,
                $frameCover,
            ): bool {
                self::assertSame('/fake/ffmpeg', $binary);
                self::assertContains($videoPath, [
                    Storage::disk('local')->path($thirdVideoPath),
                    Storage::disk('local')->path($fourthVideoPath),
                ]);
                self::assertContains($posterPath, [
                    Storage::disk('local')->path($thirdPosterPath),
                    Storage::disk('local')->path($fourthPosterPath),
                ]);
                self::assertFalse($overwrite);
                self::assertFalse($portrait);
                self::assertTrue(WebpImageValidator::isValidContents($frameCover));
                self::assertNotFalse(file_put_contents($posterPath, $frameCover));

                return true;
            })
            ->andReturn(null);

        $this->artisan('friends:discover-episodes')
            ->expectsOutputToContain(
                'Indexed 4 actual episode file(s); generated 3 poster(s) (1 embedded, 2 video frame, 0 branded), reused 1 existing poster(s).',
            )
            ->assertExitCode(0);

        self::assertSame(4, Episode::query()->count());
        self::assertSame($existingCover, Storage::disk('local')->get($firstPosterPath));
        self::assertTrue(WebpImageValidator::isValidContents(Storage::disk('local')->get($secondPosterPath)));
        self::assertSame($frameCover, Storage::disk('local')->get($thirdPosterPath));
        self::assertSame($frameCover, Storage::disk('local')->get($fourthPosterPath));
    }

    public function test_friends_discovery_does_not_hide_episodes_from_other_series(): void
    {
        Storage::fake('local');
        $series = Series::factory()->create();
        $episode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'The First Episode',
            'filename' => 'Example.Show.S01E01.mp4',
            'disk_path' => 'series/'.$series->slug.'/Season 01/Example.Show.S01E01.mp4',
            'is_available' => true,
        ]);

        $this->artisan('friends:discover-episodes')
            ->expectsOutputToContain('No matching MP4 files found.')
            ->assertExitCode(0);

        $this->assertDatabaseHas('episodes', [
            'id' => $episode->id,
            'series_id' => $series->id,
            'is_available' => true,
        ]);
    }

    private function mp4WithCover(string $cover): string
    {
        $coverData = $this->box('data', pack('N2', 14, 0).$cover);
        $coverBox = $this->box('covr', $coverData);
        $itemList = $this->box('ilst', $coverBox);
        $metadata = $this->box('meta', "\0\0\0\0".$itemList);
        $userData = $this->box('udta', $metadata);
        $movie = $this->box('moov', $userData);
        $fileType = $this->box('ftyp', 'isom'."\0\0\0\0".'isom');

        return $fileType.$movie;
    }

    private function box(string $type, string $contents): string
    {
        return pack('N', strlen($contents) + 8).$type.$contents;
    }
}
