<?php

namespace Tests\Feature;

use App\Models\Episode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class DiscoverEpisodesTest extends TestCase
{
    use RefreshDatabase;

    public function test_episode_discovery_extracts_embedded_png_cover_art_without_ffmpeg(): void
    {
        Storage::fake('local');
        $videoPath = 'friends/Season 05/Friends.S05E01.720p.NF.WEB-DL.mp4';
        $posterPath = 'friends/Season 05/Friends.S05E01.720p.NF.WEB-DL.poster.png';
        $cover = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l0cAAAAASUVORK5CYII=', true);
        Storage::disk('local')->put($videoPath, $this->mp4WithCover($cover));
        $this->mock(ExecutableFinder::class)->shouldNotReceive('find');

        $this->artisan('friends:discover-episodes')
            ->expectsOutputToContain('extracted 1 embedded cover(s)')
            ->assertExitCode(0);

        $episode = Episode::query()->sole();
        self::assertSame('Friends.S05E01.720p.NF.WEB-DL.mp4', $episode->filename);
        self::assertTrue($episode->is_available);
        Storage::disk('local')->assertExists($posterPath);
        self::assertSame($cover, Storage::disk('local')->get($posterPath));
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
