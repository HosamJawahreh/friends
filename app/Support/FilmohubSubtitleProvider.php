<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

class FilmohubSubtitleProvider
{
    public function __construct(
        private SubsourceSubtitleProvider $primaryProvider,
        private SubdlSubtitleProvider $fallbackProvider,
    ) {}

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
        bool $refreshCache = false,
    ): array {
        try {
            $primary = $refreshCache
                ? $this->primaryProvider->downloadBestMatch(
                    $title,
                    $year,
                    $imdbId,
                    $seasonNumber,
                    $episodeNumber,
                    $targetPath,
                    $releaseName,
                    true,
                )
                : $this->primaryProvider->downloadBestMatch(
                    $title,
                    $year,
                    $imdbId,
                    $seasonNumber,
                    $episodeNumber,
                    $targetPath,
                    $releaseName,
                );
        } catch (Throwable $exception) {
            Log::notice('Filmohub primary Arabic subtitle provider failed; trying the fallback provider.', [
                'exception' => $exception::class,
                'season' => $seasonNumber,
                'episode' => $episodeNumber,
            ]);
            $primary = ['path' => null, 'status' => 'unavailable'];
        }
        if ($primary['status'] === 'attached') {
            return $primary;
        }

        try {
            $fallback = $this->fallbackProvider->downloadBestMatch(
                $title,
                $year,
                $imdbId,
                $seasonNumber,
                $episodeNumber,
                $targetPath,
                $releaseName,
            );
        } catch (Throwable $exception) {
            Log::warning('Filmohub fallback Arabic subtitle provider failed.', [
                'exception' => $exception::class,
                'season' => $seasonNumber,
                'episode' => $episodeNumber,
            ]);

            return ['path' => null, 'status' => 'unavailable'];
        }
        if ($fallback['status'] === 'attached') {
            return $fallback;
        }

        if ($fallback['status'] === 'unavailable') {
            return ['path' => null, 'status' => 'unavailable'];
        }

        if ($fallback['status'] === 'no_match') {
            return ['path' => null, 'status' => 'no_match'];
        }

        return ['path' => null, 'status' => $primary['status']];
    }
}
