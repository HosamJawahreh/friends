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
        if (($movie['provider'] ?? null) === 'Filmohub' || ! $this->isPromotionalDescription($description)) {
            return $movie;
        }

        $title = trim((string) ($movie['title'] ?? ''));
        $year = $movie['year'] ?? null;
        if ($title === '' || ! is_numeric($year) || (int) $year < 1888) {
            $movie['description'] = '';

            return $movie;
        }

        try {
            $metadata = $this->resolve($title, (int) $year);
        } catch (\RuntimeException $exception) {
            Log::notice('Official movie metadata lookup failed.', [
                'provider' => $movie['provider'] ?? null,
                'reason' => $exception->getMessage(),
            ]);
            $movie['description'] = '';

            return $movie;
        }

        if ($metadata === null) {
            $movie['description'] = '';

            return $movie;
        }

        $movie['description'] = $metadata['description'];
        $movie['tmdb_id'] = $metadata['tmdb_id'];
        if (is_string($metadata['poster_url'] ?? null)) {
            $movie['poster_url'] = $metadata['poster_url'];
        }

        $sources = is_array($movie['metadata_sources'] ?? null)
            ? array_filter($movie['metadata_sources'], 'is_string')
            : [];
        $movie['metadata_sources'] = array_values(array_unique([...$sources, 'TMDb']));
        $fieldSources = is_array($movie['metadata_field_sources'] ?? null)
            ? $movie['metadata_field_sources']
            : [];
        $movie['metadata_field_sources'] = [
            ...$fieldSources,
            'description' => 'TMDb',
            'poster' => is_string($metadata['poster_url'] ?? null) ? 'TMDb' : ($fieldSources['poster'] ?? null),
        ];

        return $movie;
    }

    /** @return array{title: string, year: int|null, tmdb_id: int|null, original_language: string|null, description: string, poster_url: string|null, genres: list<string>, slug: string|null}|null */
    public function resolve(string $title, int $year): ?array
    {
        $normalizedTitle = $this->identity->normalize($title);
        if ($normalizedTitle === '' || $year < 1888) {
            return null;
        }

        $matches = [];
        foreach ($this->catalog->search($title, 'movie') as $candidate) {
            if ($this->identity->normalize($candidate['title']) === $normalizedTitle
                && $candidate['year'] === $year) {
                $matches[] = $candidate;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function isPromotionalDescription(string $description): bool
    {
        return preg_match(
            '/مشاهدة\s+(?:وتحميل|اون\s*لاين)|تحميل\s+(?:فيلم|movie)|جودة\s+عالية|بدون\s+إ?علانات\s+مزعجة|watch\s+online|full\s+(?:movie|film)\s+online|free\s+streaming/i',
            $description,
        ) === 1;
    }
}
