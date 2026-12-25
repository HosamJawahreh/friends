<?php

namespace App\Support;

interface SubtitleProvider
{
    /**
     * @return array{
     *     path: string|null,
     *     status: 'attached'|'no_match'|'not_configured'|'unavailable',
     *     metadata?: array{provider: string, release?: string, uploader?: string}
     * }
     */
    public function downloadBestMatch(
        string $title,
        ?int $year,
        ?string $imdbId,
        ?int $seasonNumber,
        ?int $episodeNumber,
        string $targetPath,
        ?string $releaseName = null,
    ): array;
}
