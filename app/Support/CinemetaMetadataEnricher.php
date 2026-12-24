<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Throwable;

class CinemetaMetadataEnricher
{
    private const API_URL = 'https://v3-cinemeta.strem.io';

    /** @var array<string, array<string, mixed>|null> */
    private array $metadataByImdbId = [];

    /** @param array<string, mixed> $movie @return array<string, mixed> */
    public function enrich(array $movie, string $provider = 'QFilm'): array
    {
        $title = trim((string) ($movie['title'] ?? ''));
        $year = $movie['year'] ?? null;
        if ($title === '' || ! is_numeric($year) || (int) $year < 1888) {
            return $movie;
        }

        $imdbId = $this->resolveImdbId($title, (int) $year);
        if ($imdbId === null) {
            return $movie;
        }

        $metadata = $this->metadata($imdbId);
        if ($metadata === null
            || $this->normalizedTitle((string) ($metadata['name'] ?? '')) !== $this->normalizedTitle($title)
            || $this->yearFrom($metadata) !== (int) $year
            || (isset($metadata['id']) && $metadata['id'] !== $imdbId)
            || (isset($metadata['imdb_id']) && $metadata['imdb_id'] !== $imdbId)) {
            return $movie;
        }

        $description = $this->description($metadata['description'] ?? null);
        if ($description !== '') {
            $movie['description'] = $description;
        }

        $posterUrl = $this->posterUrl($metadata['poster'] ?? null);
        if ($posterUrl !== null) {
            $movie['poster_url'] = $posterUrl;
        }

        $movie['imdb_id'] = $imdbId;
        $movie['metadata_sources'] = [$provider, 'Cinemeta'];
        $movie['metadata_field_sources'] = [
            'description' => $description !== '' ? 'Cinemeta' : $provider,
            'poster' => $posterUrl !== null ? 'Cinemeta' : $provider,
        ];

        return $movie;
    }

    private function resolveImdbId(string $title, int $year): ?string
    {
        try {
            $response = Http::connectTimeout(4)->timeout(8)->withoutRedirecting()
                ->acceptJson()
                ->get(self::API_URL.'/catalog/movie/top/search='.rawurlencode($title).'.json');
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $metas = $response->json('metas');
        if (! is_array($metas)) {
            return null;
        }

        $expectedTitle = $this->normalizedTitle($title);
        $matches = [];
        foreach ($metas as $meta) {
            if (! is_array($meta) || ($meta['type'] ?? 'movie') !== 'movie'
                || $this->normalizedTitle((string) ($meta['name'] ?? '')) !== $expectedTitle
                || $this->yearFrom($meta) !== $year) {
                continue;
            }

            $id = $meta['imdb_id'] ?? $meta['id'] ?? null;
            if (is_string($id) && preg_match('/^tt\d+$/', $id) === 1) {
                $matches[$id] = true;
            }
        }

        if (count($matches) !== 1) {
            return null;
        }

        return array_key_first($matches);
    }

    /** @return array<string, mixed>|null */
    private function metadata(string $imdbId): ?array
    {
        if (array_key_exists($imdbId, $this->metadataByImdbId)) {
            return $this->metadataByImdbId[$imdbId];
        }

        try {
            $response = Http::connectTimeout(4)->timeout(8)->withoutRedirecting()
                ->acceptJson()
                ->get(self::API_URL.'/meta/movie/'.$imdbId.'.json');
        } catch (Throwable) {
            return $this->metadataByImdbId[$imdbId] = null;
        }

        $metadata = $response->successful() ? $response->json('meta') : null;

        return $this->metadataByImdbId[$imdbId] = is_array($metadata) ? $metadata : null;
    }

    /** @param array<string, mixed> $metadata */
    private function yearFrom(array $metadata): ?int
    {
        foreach (['year', 'releaseInfo', 'released'] as $key) {
            $value = $metadata[$key] ?? null;
            if ((is_string($value) || is_int($value))
                && preg_match('/(?:^|\D)((?:19|20)\d{2})(?:\D|$)/', (string) $value, $match) === 1) {
                return (int) $match[1];
            }
        }

        return null;
    }

    private function normalizedTitle(string $title): string
    {
        $title = mb_strtolower($title);
        $title = preg_replace('/[\s(\[]+(?:19|20)\d{2}[)\]]?\s*$/u', ' ', $title) ?? $title;

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $title) ?? '');
    }

    private function description(mixed $description): string
    {
        if (! is_string($description)) {
            return '';
        }

        $description = html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_substr(trim(preg_replace('/\s+/u', ' ', $description) ?? ''), 0, 2000);
    }

    private function posterUrl(mixed $poster): ?string
    {
        if (! is_string($poster) || filter_var($poster, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($poster);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $approvedHosts = array_map('strtolower', config('movie_imports.cinemeta_poster_hosts', []));
        if (($parts['scheme'] ?? null) !== 'https' || ! in_array($host, $approvedHosts, true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        return $poster;
    }
}
