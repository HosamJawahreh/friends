<?php

namespace App\Support;

class EpisodeFilename
{
    /**
     * @param  array{season: int, episode: int, title: string}|null  $metadata
     */
    public static function title(string $filename, ?array $metadata, int $episodeNumber): string
    {
        if ($metadata !== null) {
            return $metadata['title'] !== "Episode {$metadata['episode']}"
                ? $metadata['title']
                : "Episode {$episodeNumber}";
        }

        $filenameTitle = trim(preg_replace('/[._-]+/', ' ', pathinfo($filename, PATHINFO_FILENAME)) ?? '');

        return $filenameTitle !== '' && ! preg_match('/^Episode \d+$/i', $filenameTitle)
            ? $filenameTitle
            : "Episode {$episodeNumber}";
    }

    /**
     * @return array{season: int, episode: int, title: string}|null
     */
    public static function parse(string $filename): ?array
    {
        $stem = pathinfo($filename, PATHINFO_FILENAME);

        if (! preg_match('/S(?<season>\d{1,2})E(?<episode>\d{1,2})(?!\d)/i', $stem, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $season = (int) $match['season'][0];
        $episode = (int) $match['episode'][0];

        if ($season < 1 || $season > 99 || $episode < 1) {
            return null;
        }

        $suffix = substr($stem, $match[0][1] + strlen($match[0][0]));
        $suffix = preg_replace(
            '/(?:^|[._ -])(?:2160p|1080p|720p|480p|NF|WEB[._ -]?DL|WEBRip|BluRay|x264|x265|H264|H265|AAC|PROPER|REPACK)(?:$|[._ -]).*$/i',
            '',
            $suffix,
        ) ?? $suffix;
        $title = trim(preg_replace('/[._-]+/', ' ', $suffix) ?? $suffix);

        return [
            'season' => $season,
            'episode' => $episode,
            'title' => $title !== '' ? $title : "Episode {$episode}",
        ];
    }
}
