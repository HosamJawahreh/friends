<?php

namespace Tests\Feature;

use App\Models\Episode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DiscoverEpisodesTest extends TestCase
{
    use RefreshDatabase;

    public function test_discovery_indexes_mp4_files_without_extracting_or_generating_covers(): void
    {
        Storage::fake('local');
        $embeddedCover = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l0cAAAAASUVORK5CYII=', true);
        $existingCover = 'existing webp cover';
        $firstVideoPath = 'friends/Season 05/Friends.S05E01.720p.NF.WEB-DL.mp4';
        $firstPosterPath = 'friends/Season 05/Friends.S05E01.720p.NF.WEB-DL.poster.webp';
        $secondVideoPath = 'friends/Season 05/Friends.S05E02.720p.NF.WEB-DL.mp4';
        $secondPosterPath = 'friends/Season 05/Friends.S05E02.720p.NF.WEB-DL.poster.webp';
        Storage::disk('local')->put($firstVideoPath, 'video without cover metadata');
        Storage::disk('local')->put($firstPosterPath, $existingCover);
        Storage::disk('local')->put($secondVideoPath, $this->mp4WithCover($embeddedCover));

        $this->artisan('friends:discover-episodes')
            ->expectsOutputToContain('Indexed 2 actual episode file(s).')
            ->assertExitCode(0);

        self::assertSame(2, Episode::query()->count());
        self::assertSame($existingCover, Storage::disk('local')->get($firstPosterPath));
        self::assertFalse(Storage::disk('local')->exists($secondPosterPath));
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
