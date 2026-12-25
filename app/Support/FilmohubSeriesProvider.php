<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class FilmohubSeriesProvider
{
    private const SITE_URL = 'https://www.filmohub.com';

    public function __construct(
        private FilmohubCatalogSearch $catalogSearch,
        private MovieImportIdentity $identity,
    ) {}

    /**
     * @return list<array{
     *     title: string,
     *     year: int|null,
     *     tmdb_id: int|null,
     *     original_language: string|null,
     *     description: string,
     *     poster_url: string|null,
     *     genres: list<string>,
     *     source_url: string
     * }>
     */
    public function search(string $query): array
    {
        $results = [];
        foreach ($this->catalogSearch->search($query, 'tv') as $candidate) {
            if (! $this->identity->matchesSearch($candidate['title'], $query)) {
                continue;
            }

            $slug = $candidate['slug'] ?? Str::slug($candidate['title']);
            if (! is_string($slug) || $slug === '' || preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
                continue;
            }

            $results[] = [
                ...$candidate,
                'source_url' => self::SITE_URL.'/foreign/tv/'.$slug,
            ];

            if (count($results) >= 10) {
                break;
            }
        }

        return $results;
    }

    /**
     * @return array{
     *     title: string,
     *     year: int|null,
     *     imdb_id: string|null,
     *     source_url: string,
     *     episodes: list<array{season_number: int, episode_number: int, title: string, filename: string}>
     * }
     */
    public function inspect(string $url): array
    {
        $catalog = $this->catalog($url);
        $episodes = array_map(static function (array $episode): array {
            unset($episode['url']);

            return $episode;
        }, $catalog['episodes']);

        return [
            'title' => $catalog['title'],
            'year' => $catalog['year'],
            'imdb_id' => $catalog['imdb_id'],
            'source_url' => $catalog['source_url'],
            'episodes' => $episodes,
        ];
    }

    /** @return array{url: string, filename: string, referer: string} */
    public function resolveEpisode(string $sourceUrl, int $seasonNumber, int $episodeNumber): array
    {
        $catalog = $this->catalog($sourceUrl);

        foreach ($catalog['episodes'] as $episode) {
            if ($episode['season_number'] === $seasonNumber && $episode['episode_number'] === $episodeNumber) {
                return [
                    'url' => $episode['url'],
                    'filename' => $episode['filename'],
                    'referer' => $catalog['source_url'],
                ];
            }
        }

        throw new RuntimeException(sprintf('Filmohub no longer lists season %02d episode %02d.', $seasonNumber, $episodeNumber));
    }

    /**
     * @return array{
     *     title: string,
     *     year: int|null,
     *     imdb_id: string|null,
     *     source_url: string,
     *     episodes: list<array{season_number: int, episode_number: int, title: string, filename: string, url: string}>
     * }
     */
    private function catalog(string $url): array
    {
        $sourceUrl = $this->approvedSeriesUrl($url);
        $html = $this->getPage($sourceUrl);
        $document = $this->document($html);
        $xpath = new \DOMXPath($document);
        $titleNode = $xpath->query('//h1')->item(0);
        $title = $titleNode instanceof \DOMNode ? trim($titleNode->textContent) : '';

        if ($title === '') {
            throw new RuntimeException('Filmohub did not provide a valid series title.');
        }

        $episodes = $this->episodes($xpath, $title);
        if ($episodes === []) {
            throw new RuntimeException('Filmohub did not provide any non-dubbed 720p episodes for this series.');
        }

        return [
            'title' => $title,
            'year' => $this->year($xpath),
            'imdb_id' => $this->imdbId($xpath),
            'source_url' => $sourceUrl,
            'episodes' => $episodes,
        ];
    }

    private function getPage(string $url): string
    {
        try {
            $response = Http::connectTimeout(5)
                ->timeout(20)
                ->withoutRedirecting()
                ->withOptions(['stream' => true])
                ->withHeaders(['Accept' => 'text/html,application/xhtml+xml'])
                ->get($url);
        } catch (Throwable) {
            throw new RuntimeException('Filmohub could not be reached. Try again later.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('Filmohub returned an unavailable or invalid series page.');
        }

        $bodyStream = $response->toPsrResponse()->getBody();
        if ($bodyStream->isSeekable()) {
            $bodyStream->rewind();
        }
        $body = $bodyStream->read(5_000_001);
        if (strlen($body) > 5_000_000) {
            throw new RuntimeException('Filmohub returned an unavailable or invalid series page.');
        }

        return $body;
    }

    /** @return list<array{season_number: int, episode_number: int, title: string, filename: string, url: string}> */
    private function episodes(\DOMXPath $xpath, string $title): array
    {
        $links = $xpath->query('//a[@href]');
        if ($links === false) {
            return [];
        }

        $prefix = str_replace(' ', '.', trim($title));
        $pattern = '~^'.preg_quote($prefix, '~')
            .'\\.S(?<season>\\d{1,2})E(?<episode>\\d{1,2})\\..*?720p.*?SoftSub.*\\.mkv$~i';
        $episodes = [];

        foreach ($links as $link) {
            if (! $link instanceof \DOMElement) {
                continue;
            }

            $media = $this->episodeMedia($link->getAttribute('href'));
            if ($media === null || preg_match($pattern, $media['filename'], $match) !== 1
                || preg_match('/dub|duble|farsi|persian/i', $media['filename']) === 1) {
                continue;
            }

            $seasonNumber = (int) $match['season'];
            $episodeNumber = (int) $match['episode'];
            if ($seasonNumber < 1 || $seasonNumber > 99 || $episodeNumber < 1 || $episodeNumber > 999) {
                continue;
            }

            $key = sprintf('%02d-%03d', $seasonNumber, $episodeNumber);
            $episodes[$key] = [
                'season_number' => $seasonNumber,
                'episode_number' => $episodeNumber,
                'title' => 'Episode '.$episodeNumber,
                'filename' => $media['filename'],
                'url' => $media['url'],
            ];
        }

        ksort($episodes, SORT_NATURAL);

        return array_values($episodes);
    }

    /** @return array{filename: string, url: string}|null */
    private function episodeMedia(string $href): ?array
    {
        $parsedLink = parse_url($href);
        if (! is_array($parsedLink) || ! str_starts_with((string) ($parsedLink['path'] ?? ''), '/api/cdn/go')) {
            return null;
        }

        parse_str((string) ($parsedLink['query'] ?? ''), $query);
        $url = $query['url'] ?? null;
        if (! is_string($url) || ! $this->isApprovedMediaUrl($url)) {
            return null;
        }

        $filename = rawurldecode(basename((string) parse_url($url, PHP_URL_PATH)));
        if ($filename === '') {
            return null;
        }

        return ['filename' => $filename, 'url' => $url];
    }

    private function approvedSeriesUrl(string $url): string
    {
        $parsed = parse_url(trim($url));
        $path = is_array($parsed) ? (string) ($parsed['path'] ?? '') : '';

        if (! is_array($parsed)
            || strtolower((string) ($parsed['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parsed['host'] ?? '')) !== 'www.filmohub.com'
            || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['port'])
            || preg_match('~^/foreign/tv/[a-z0-9-]+/?$~i', $path) !== 1) {
            throw new RuntimeException('Enter a valid Filmohub series page URL.');
        }

        return self::SITE_URL.$path;
    }

    private function isApprovedMediaUrl(string $url): bool
    {
        $parsed = parse_url($url);
        $host = is_array($parsed) ? strtolower((string) ($parsed['host'] ?? '')) : '';

        return is_array($parsed)
            && strtolower((string) ($parsed['scheme'] ?? '')) === 'https'
            && ! isset($parsed['user']) && ! isset($parsed['pass'])
            && (! isset($parsed['port']) || (int) $parsed['port'] === 443)
            && $host !== ''
            && in_array($host, array_map('strtolower', config('movie_imports.filmohub_media_hosts', [])), true)
            && strtolower(pathinfo((string) ($parsed['path'] ?? ''), PATHINFO_EXTENSION)) === 'mkv';
    }

    private function imdbId(\DOMXPath $xpath): ?string
    {
        $links = $xpath->query('//a[@href]');
        if ($links === false) {
            return null;
        }

        foreach ($links as $link) {
            if ($link instanceof \DOMElement
                && preg_match('~imdb\.com/title/(tt\d+)~i', $link->getAttribute('href'), $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }

    private function year(\DOMXPath $xpath): ?int
    {
        $scripts = $xpath->query('//script[@type="application/ld+json"]');
        if ($scripts === false) {
            return null;
        }

        foreach ($scripts as $script) {
            $data = json_decode($script->textContent, true);
            if (is_array($data) && preg_match('/\b((?:19|20)\d{2})\b/', (string) ($data['datePublished'] ?? ''), $match) === 1) {
                return (int) $match[1];
            }
        }

        return null;
    }

    private function document(string $html): \DOMDocument
    {
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $document;
    }
}
