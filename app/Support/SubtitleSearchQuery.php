<?php

namespace App\Support;

final readonly class SubtitleSearchQuery
{
    public function __construct(
        public string $title,
        public ?int $year,
        public ?string $imdbId,
        public ?int $tmdbId,
        public ?int $seasonNumber,
        public ?int $episodeNumber,
        public ?string $languageCode,
        public ?string $releaseName,
        public ?float $deadlineAt = null,
    ) {}

    public function remainingTimeoutSeconds(int $maximum): int
    {
        if ($this->deadlineAt === null) {
            return max(1, $maximum);
        }

        return max(0, min(max(1, $maximum), (int) ceil($this->deadlineAt - microtime(true))));
    }

    public function cacheKey(): string
    {
        return hash('sha256', json_encode([
            'title' => mb_strtolower(trim($this->title)),
            'year' => $this->year,
            'imdb_id' => $this->imdbId,
            'tmdb_id' => $this->tmdbId,
            'season' => $this->seasonNumber,
            'episode' => $this->episodeNumber,
            'language' => $this->languageCode,
            'release' => $this->releaseName,
        ], JSON_THROW_ON_ERROR));
    }
}
