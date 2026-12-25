<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class FilmohubCatalogSearch
{
    private const SEARCH_URL = 'https://www.filmohub.com/api/search/stream';

    private const MAX_RESPONSE_BYTES = 4_000_000;

    /**
     * @return list<array{
     *     title: string,
     *     year: int|null,
     *     tmdb_id: int|null,
     *     original_language: string|null,
     *     description: string,
     *     poster_url: string|null,
     *     genres: list<string>,
     *     slug: string|null
     * }>
     */
    public function search(string $query, string $kind): array
    {
        if (! in_array($kind, ['movie', 'tv'], true)) {
            throw new RuntimeException('Filmohub search type is invalid.');
        }

        try {
            $response = Http::connectTimeout(5)
                ->timeout(20)
                ->withoutRedirecting()
                ->withOptions(['stream' => true])
                ->withHeaders(['Accept' => 'text/event-stream'])
                ->get(self::SEARCH_URL, [
                    'q' => trim($query),
                    'kind' => $kind,
                    'region' => 'foreign',
                    'sort' => 'relevance',
                ]);
        } catch (Throwable $exception) {
            throw new RuntimeException('Filmohub search could not be completed. Try again later.', 0, $exception);
        }

        if (! $response->successful()
            || ! str_starts_with(strtolower((string) $response->header('Content-Type')), 'text/event-stream')) {
            throw new RuntimeException('Filmohub returned an unavailable or invalid search response.');
        }

        $bodyStream = $response->toPsrResponse()->getBody();
        if ($bodyStream->isSeekable()) {
            $bodyStream->rewind();
        }
        $body = $bodyStream->read(self::MAX_RESPONSE_BYTES + 1);
        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            throw new RuntimeException('Filmohub returned an unavailable or invalid search response.');
        }

        $results = [];
        $event = null;
        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            if (str_starts_with($line, 'event:')) {
                $event = trim(substr($line, 6));

                continue;
            }

            if ($event !== 'result' || ! str_starts_with($line, 'data:')) {
                continue;
            }

            $payload = json_decode(trim(substr($line, 5)), true);
            $titleData = is_array($payload) && is_array($payload['title'] ?? null)
                ? $payload['title']
                : null;
            if ($titleData === null
                || ($titleData['mediaType'] ?? null) !== $kind
                || ($payload['source'] ?? null) === 'persian'
                || ! is_string($titleData['title'] ?? null)
                || trim($titleData['title']) === '') {
                continue;
            }

            $year = filter_var($titleData['releaseYear'] ?? null, FILTER_VALIDATE_INT);
            $tmdbId = filter_var($titleData['tmdbId'] ?? null, FILTER_VALIDATE_INT);
            $language = is_string($titleData['originalLanguage'] ?? null)
                ? strtolower(trim($titleData['originalLanguage']))
                : null;

            $results[] = [
                'title' => trim($titleData['title']),
                'year' => $year !== false && $year >= 1888 ? $year : null,
                'tmdb_id' => $tmdbId !== false && $tmdbId > 0 ? $tmdbId : null,
                'original_language' => $language !== null && preg_match('/^[a-z]{2,3}$/', $language) === 1
                    ? $language
                    : null,
                'description' => is_string($titleData['overview'] ?? null)
                    ? mb_substr(trim(strip_tags($titleData['overview'])), 0, 2000)
                    : '',
                'poster_url' => $this->posterUrl($titleData['posterUrl'] ?? null),
                'genres' => $this->genres($titleData['genres'] ?? null),
                'slug' => is_string($titleData['slug'] ?? null)
                    && preg_match('/^[a-z0-9-]+$/', $titleData['slug']) === 1
                    ? $titleData['slug']
                    : null,
            ];

            if (count($results) >= 30) {
                break;
            }
        }

        return $results;
    }

    private function posterUrl(mixed $path): ?string
    {
        return is_string($path) && str_starts_with($path, '/api/img?')
            ? 'https://www.filmohub.com'.$path
            : null;
    }

    /** @return list<string> */
    private function genres(mixed $genres): array
    {
        if (! is_array($genres)) {
            return [];
        }

        return array_values(array_filter(
            array_slice($genres, 0, 10),
            static fn (mixed $genre): bool => is_string($genre) && trim($genre) !== '',
        ));
    }
}
