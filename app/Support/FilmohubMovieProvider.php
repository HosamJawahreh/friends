<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class FilmohubMovieProvider implements MovieSourceProvider
{
    private const SITE_URL = 'https://www.filmohub.com';

    private const MAX_RESULTS = 8;

    public function __construct(
        private FilmohubCatalogSearch $catalogSearch,
        private CinemetaMetadataEnricher $cinemeta,
        private MovieImportIdentity $identity,
        private FilmohubStreamReader $streamReader,
    ) {}

    public function providerId(): string
    {
        return 'Filmohub';
    }

    /** @return list<array<string, mixed>> */
    public function search(string $query): array
    {
        $results = [];
        foreach ($this->catalogSearch->search($query, 'movie') as $candidate) {
            if (! $this->identity->matchesSearch($candidate['title'], $query)) {
                continue;
            }

            $sourceUrl = $this->movieUrl($candidate);
            if ($sourceUrl === null) {
                continue;
            }

            try {
                $document = $this->document($this->getPage($sourceUrl));
                $titleNode = (new \DOMXPath($document))->query('//h1')->item(0);
                $pageTitle = $titleNode instanceof \DOMNode ? trim($titleNode->textContent) : '';
                if ($pageTitle === ''
                    || $this->identity->normalize($pageTitle) !== $this->identity->normalize($candidate['title'])) {
                    continue;
                }

                $qualityOptions = $this->qualityOptions($document, $sourceUrl);
                if ($qualityOptions === []) {
                    continue;
                }

                $movie = [
                    'provider' => $this->providerId(),
                    'external_id' => $candidate['tmdb_id'] === null ? '' : (string) $candidate['tmdb_id'],
                    'title' => $pageTitle,
                    'original_title' => $pageTitle,
                    'year' => $candidate['year'],
                    'tmdb_id' => $candidate['tmdb_id'],
                    'type' => 'movie',
                    'description' => $candidate['description'],
                    'poster_url' => $candidate['poster_url'],
                    'metadata_sources' => is_int($candidate['tmdb_id']) ? ['TMDb'] : [],
                    'metadata_field_sources' => [
                        ...($candidate['description'] !== '' && is_int($candidate['tmdb_id'])
                            ? ['description' => 'TMDb']
                            : []),
                        ...(is_string($candidate['poster_url']) && is_int($candidate['tmdb_id'])
                            ? ['poster' => 'TMDb']
                            : []),
                    ],
                    'genres' => $candidate['genres'],
                    'source_url' => $sourceUrl,
                    'original_language' => $candidate['original_language'],
                    'quality_options' => $qualityOptions,
                ];
                $results[] = $this->cinemeta->enrich($movie, $this->providerId());
            } catch (RuntimeException) {
                continue;
            }

            if (count($results) >= self::MAX_RESULTS) {
                break;
            }
        }

        return $results;
    }

    /** @param array<string, mixed> $selection @return array<string, mixed> */
    public function resolveDownload(
        array $selection,
        string $sourceUrl,
        MediaResponseUrlValidator $validator,
        ?int $importId = null,
    ): array {
        $downloadPageUrl = $selection['download_page_url'] ?? null;
        $quality = $selection['quality'] ?? null;
        if (! is_string($downloadPageUrl) || $downloadPageUrl !== $sourceUrl
            || ! is_string($quality) || preg_match('/^\d{3,4}p$/', $quality) !== 1
            || $this->approvedMovieUrl($sourceUrl) === null) {
            throw new RuntimeException('The Filmohub download selection is invalid. Search again and select a quality.');
        }

        $document = $this->document($this->getPage($sourceUrl));
        $selected = collect($this->mediaOptions($document))
            ->first(fn (array $option): bool => $option['quality'] === $quality);
        if (! is_array($selected)) {
            throw new RuntimeException('The selected Filmohub quality is no longer available. Select the movie again.');
        }

        return $validator->validate([
            'provider' => $this->providerId(),
            'url' => $selected['url'],
            'quality' => $quality,
            'filename' => $selected['filename'],
            'referer' => $sourceUrl,
        ], $sourceUrl, config('movie_imports.filmohub_media_hosts', []), true, $importId);
    }

    /** @return list<array{quality: string, displayed_size: string, download_page_url: string}> */
    private function qualityOptions(\DOMDocument $document, string $sourceUrl): array
    {
        return array_map(static fn (array $option): array => [
            'quality' => $option['quality'],
            'displayed_size' => '',
            'download_page_url' => $sourceUrl,
        ], $this->mediaOptions($document));
    }

    /**
     * @return list<array{quality: string, url: string, filename: string, rank: int}>
     */
    private function mediaOptions(\DOMDocument $document): array
    {
        $links = (new \DOMXPath($document))->query('//a[@href]');
        if ($links === false) {
            return [];
        }

        $byQuality = [];
        foreach ($links as $link) {
            if (! $link instanceof \DOMElement) {
                continue;
            }

            $media = $this->mediaLink($link->getAttribute('href'));
            if ($media === null
                || preg_match('/soft.?sub/i', $media['filename']) !== 1
                || preg_match('/hard.?sub|dub|farsi|persian/i', $media['filename']) === 1
                || preg_match('/(?<!\d)(?<resolution>2160|1080|720|480|360)p(?!\d)/i', $media['filename'], $match) !== 1) {
                continue;
            }

            $quality = strtolower($match['resolution'].'p');
            $extension = strtolower(pathinfo($media['filename'], PATHINFO_EXTENSION));
            $rank = ($extension === 'mp4' ? 20 : 0)
                + (preg_match('/x264|h\.?264/i', $media['filename']) === 1 ? 10 : 0)
                + (preg_match('/x265|h\.?265|hevc/i', $media['filename']) === 1 ? -5 : 0);
            if (isset($byQuality[$quality]) && $byQuality[$quality]['rank'] >= $rank) {
                continue;
            }

            $byQuality[$quality] = [
                'quality' => $quality,
                'url' => $media['url'],
                'filename' => $media['filename'],
                'rank' => $rank,
            ];
        }

        uksort($byQuality, static fn (string $left, string $right): int => (int) $right <=> (int) $left);

        return array_values($byQuality);
    }

    /** @return array{url: string, filename: string}|null */
    private function mediaLink(string $href): ?array
    {
        $link = parse_url($href);
        if (! is_array($link) || ($link['path'] ?? null) !== '/api/cdn/go') {
            return null;
        }

        parse_str((string) ($link['query'] ?? ''), $query);
        $url = $query['url'] ?? null;
        if (! is_string($url) || ! $this->isApprovedMediaUrl($url)) {
            return null;
        }

        $filename = rawurldecode(basename((string) parse_url($url, PHP_URL_PATH)));
        if ($filename === '' || ! in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['mkv', 'mp4'], true)) {
            return null;
        }

        return ['url' => $url, 'filename' => $filename];
    }

    private function isApprovedMediaUrl(string $url): bool
    {
        $parsed = parse_url($url);
        $host = is_array($parsed) ? strtolower((string) ($parsed['host'] ?? '')) : '';

        return is_array($parsed)
            && strtolower((string) ($parsed['scheme'] ?? '')) === 'https'
            && ! isset($parsed['user']) && ! isset($parsed['pass'])
            && (! isset($parsed['port']) || (int) $parsed['port'] === 443)
            && in_array($host, array_map('strtolower', config('movie_imports.filmohub_media_hosts', [])), true);
    }

    /** @param array<string, mixed> $candidate */
    private function movieUrl(array $candidate): ?string
    {
        $slug = is_string($candidate['slug'] ?? null) ? $candidate['slug'] : '';
        if ($slug === '') {
            $slug = Str::slug($candidate['title']);
        }

        if ($slug === '' || preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
            return null;
        }

        return self::SITE_URL.'/foreign/movie/'.$slug;
    }

    private function approvedMovieUrl(string $url): ?string
    {
        $parsed = parse_url($url);
        $path = is_array($parsed) ? (string) ($parsed['path'] ?? '') : '';

        return is_array($parsed)
            && strtolower((string) ($parsed['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parsed['host'] ?? '')) === 'www.filmohub.com'
            && ! isset($parsed['user']) && ! isset($parsed['pass']) && ! isset($parsed['port'])
            && preg_match('~^/foreign/movie/[a-z0-9-]+/?$~i', $path) === 1
                ? self::SITE_URL.$path
                : null;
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
        } catch (Throwable $exception) {
            throw new RuntimeException('Filmohub could not be reached. Try again later.', 0, $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException('Filmohub returned an unavailable or invalid movie page.');
        }

        return $this->streamReader->readToEnd($response->toPsrResponse()->getBody(), 5_000_000);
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
