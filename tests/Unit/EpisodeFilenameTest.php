<?php

namespace Tests\Unit;

use App\Support\EpisodeFilename;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EpisodeFilenameTest extends TestCase
{
    #[DataProvider('validEpisodeNames')]
    public function test_it_extracts_season_and_episode_from_realistic_names(string $filename, int $season, int $episode, string $title): void
    {
        self::assertSame([
            'season' => $season,
            'episode' => $episode,
            'title' => $title,
        ], EpisodeFilename::parse($filename));
    }

    public static function validEpisodeNames(): array
    {
        return [
            'release suffix without a title' => ['Friends.S05E01.720p.NF.WEB-DL.mp4', 5, 1, 'Episode 1'],
            'title before release suffix' => ['Friends.S02E07.The.One.With.The.Party.720p.WEB-DL.mp4', 2, 7, 'The One With The Party'],
            'case-insensitive season tag' => ['friends.s10e18.mp4', 10, 18, 'Episode 18'],
            'later series season' => ['Example.Show.S11E01.The.Premiere.mp4', 11, 1, 'The Premiere'],
        ];
    }

    #[DataProvider('invalidEpisodeNames')]
    public function test_it_ignores_names_that_are_not_supported_episodes(string $filename): void
    {
        self::assertNull(EpisodeFilename::parse($filename));
    }

    public static function invalidEpisodeNames(): array
    {
        return [
            'no episode marker' => ['Friends.Special.720p.mp4'],
            'season zero' => ['Friends.S00E01.mp4'],
            'season outside the supported filename range' => ['Example.Show.S100E01.mp4'],
            'episode outside the supported filename range' => ['Example.Show.S01E100.mp4'],
            'zero episode' => ['Friends.S01E00.mp4'],
        ];
    }
}
