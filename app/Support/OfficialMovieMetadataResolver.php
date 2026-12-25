<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

class OfficialMovieMetadataResolver
{
    public function __construct(
        private FilmohubCatalogSearch $catalog,
        private MovieImportIdentity $identity,
    ) {}

    /** @param array<string, mixed> $movie
     * @return array<string, mixed>
     */
    public function enrich(array $movie): array
    {
        $description = (string) ($movie['description'] ?? '');
        $sources = is_array($movie['metadata_sources'] ?? null)
            ? array_filter($movie['metadata_sources'], 'is_string')
            : [];
        $fieldSources = is_array($movie['metadata_field_sources'] ?? null)
            ? $movie['metadata_field_sources']
            : [];
        $title = trim((string) ($movie['title'] ?? ''));
        $year = is_numeric($movie['year'] ?? null) && (int) $movie['year'] >= 1888
            ? (int) $movie['year']
            : $this->yearFromTitle($title);
        $tmdbId = is_numeric($movie['tmdb_id'] ?? null) && (int) $movie['tmdb_id'] > 0
            ? (int) $movie['tmdb_id']
            : null;

        if (($movie['provider'] ?? null) === 'Filmohub' && $tmdbId !== null) {
            return $movie;
        }

        if (in_array($fieldSources['description'] ?? null, ['Cinemeta', 'TMDb'], true)
            && in_array($fieldSources['poster'] ?? null, ['Cinemeta', 'TMDb'], true)
            && ! $this->isPromotionalDescription($description)) {
            return $movie;
        }

        if ($title === '') {
            if ($this->isPromotionalDescription($description)) {
                $movie['description'] = '';
            }

            return $movie;
        }

        try {
            $metadata = $this->resolve($title, $year, $tmdbId);
        } catch (\RuntimeException $exception) {
            Log::notice('Official movie metadata lookup failed.', [
                'provider' => $movie['provider'] ?? null,
                'reason' => $exception->getMessage(),
            ]);
            if ($this->isPromotionalDescription($description)) {
                $movie['description'] = '';
            }

            return $movie;
        }

        if ($metadata === null) {
            if ($this->isPromotionalDescription($description)) {
                $movie['description'] = '';
            }

            return $movie;
        }

        if ($metadata['description'] !== '') {
            $movie['description'] = $metadata['description'];
        } elseif ($this->isPromotionalDescription($description)) {
            $movie['description'] = '';
        }
        $movie['tmdb_id'] = $metadata['tmdb_id'];
        if (is_string($metadata['poster_url'] ?? null)) {
            $movie['poster_url'] = $metadata['poster_url'];
        }

        $movie['metadata_sources'] = array_values(array_unique([...$sources, 'TMDb']));
        if ($metadata['description'] !== '') {
            $fieldSources['description'] = 'TMDb';
        }
        if (is_string($metadata['poster_url'] ?? null)) {
            $fieldSources['poster'] = 'TMDb';
        }
        $movie['metadata_field_sources'] = $fieldSources;

        return $movie;
    }

    /** @return array{title: string, year: int|null, tmdb_id: int|null, original_language: string|null, description: string, poster_url: string|null, genres: list<string>, slug: string|null}|null */
    public function resolve(string $title, ?int $year, ?int $tmdbId = null): ?array
    {
        $normalizedTitle = $this->identity->normalize($title);
        if ($normalizedTitle === '' || ($year !== null && $year < 1888) || ($tmdbId !== null && $tmdbId < 1)) {
            return null;
        }

        $matches = [];
        foreach ($this->catalog->search($title, 'movie') as $candidate) {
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

    private function yearFromTitle(string $title): ?int
    {
        return preg_match('/(?<!\d)((?:19|20)\d{2})(?!\d)/u', $title, $match) === 1
            ? (int) $match[1]
            : null;
    }

    private function isPromotionalDescription(string $description): bool
    {
        return preg_match(
            '/مشاهدة\s+(?:وتحميل|اون\s*لاين)|تحميل\s+(?:فيلم|movie)|جودة\s+عالية|بدون\s+إ?علانات\s+مزعجة|watch\s+online|full\s+(?:movie|film)\s+online|free\s+streaming/i',
            $description,
        ) === 1;
    }
}
