<?php

namespace App\Support;

class OfficialSeriesMetadataResolver
{
    public function __construct(
        private FilmohubCatalogSearch $catalog,
        private MovieImportIdentity $identity,
    ) {}

    /**
     * @return array{
     *     title: string,
     *     year: int|null,
     *     tmdb_id: int|null,
     *     original_language: string|null,
     *     description: string,
     *     poster_url: string|null,
     *     genres: list<string>,
     *     slug: string|null
     * }|null
     */
    public function resolve(string $title, ?int $year = null, ?int $tmdbId = null): ?array
    {
        $normalizedTitle = $this->identity->normalize($title);
        if ($normalizedTitle === '' || ($year !== null && $year < 1888) || ($tmdbId !== null && $tmdbId < 1)) {
            return null;
        }

        $matches = [];
        foreach ($this->catalog->search($title, 'tv') as $candidate) {
            if ($this->identity->normalize($candidate['title']) !== $normalizedTitle
                || ($year !== null && $candidate['year'] !== $year)
                || ($tmdbId !== null && $candidate['tmdb_id'] !== $tmdbId)
                || ! is_int($candidate['tmdb_id'])) {
                continue;
            }

            $matches[$candidate['tmdb_id']] = $candidate;
        }

        return count($matches) === 1 ? array_values($matches)[0] : null;
    }
}
