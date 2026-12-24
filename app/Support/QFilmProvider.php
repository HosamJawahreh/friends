<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class QFilmProvider implements MovieSourceProvider
{
    private const MAX_RESULTS = 20;

    public function __construct(private CinemetaMetadataEnricher $cinemeta) {}

    public function providerId(): string
    {
        return 'QFilm';
    }

    /** @return list<array<string, mixed>> */
    public function search(string $query): array
    {
        $response = $this->getPage($this->siteUrl('/browse.php'), ['q' => $query]);
        $document = $this->document($response);
        $xpath = new \DOMXPath($document);
        $cards = $xpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " title-card ")]');
        $urls = [];

        if ($cards !== false) {
            foreach ($cards as $card) {
                if (! $card instanceof \DOMElement) {
                    continue;
                }
                $url = $this->approvedSiteUrl($card->getAttribute('href'), '/movie/');
                if ($url !== null) {
                    $urls[$url] = true;
                }
                if (count($urls) >= self::MAX_RESULTS) {
                    break;
                }
            }
        }

        $results = [];
        foreach (array_keys($urls) as $url) {
            try {
                $movie = $this->movie($url);
                if ($movie !== null) {
                    $results[] = $this->cinemeta->enrich($movie, $this->providerId());
                }
            } catch (RuntimeException) {
                // A malformed detail page should not hide other valid search cards.
            }
        }

        return $results;
    }

    /** @return array<string, mixed>|null */
    private function movie(string $sourceUrl): ?array
    {
        $detailResponse = $this->getPage($sourceUrl);
        $movie = $this->movieJsonLd($this->document($detailResponse));
        if ($movie === null) {
            return null;
        }

        $externalId = basename((string) parse_url($sourceUrl, PHP_URL_PATH));
        if ($externalId === '' || preg_match('/^[A-Za-z0-9_-]+$/', $externalId) !== 1) {
            return null;
        }

        $title = trim((string) ($movie['name'] ?? ''));
        if ($title === '') {
            return null;
        }

        $downloadPageUrl = $this->siteUrl('/download/movie/'.$externalId);
        $downloadResponse = $this->getPage($downloadPageUrl);
        $qualities = array_map(fn (array $quality): array => [
            'quality' => $quality['quality'],
            'displayed_size' => $quality['displayed_size'],
            'download_page_url' => $downloadPageUrl,
            'provider' => $this->providerId(),
        ], $this->qualityOptions($this->document($downloadResponse)));

        return [
            'provider' => $this->providerId(),
            'external_id' => $externalId,
            'title' => $title,
            'original_title' => $title,
            'year' => $this->year($movie),
            'type' => 'movie',
            'description' => $this->editorialDescription($movie['description'] ?? null),
            'poster_url' => $this->posterUrl($movie['image'] ?? null),
            'genres' => $this->stringList($movie['genre'] ?? []),
            'duration' => is_string($movie['duration'] ?? null) ? $movie['duration'] : null,
            'source_url' => $sourceUrl,
            'download_page_url' => $downloadPageUrl,
            'quality_options' => $qualities,
        ];
    }

    /** @param array<string, mixed> $selection @return array<string, mixed> */
    public function resolveDownload(array $selection, string $sourceUrl, MediaResponseUrlValidator $validator, ?int $importId = null): array
    {
        $downloadPageUrl = $selection['download_page_url'] ?? null;
        $quality = $selection['quality'] ?? null;
        if (! is_string($downloadPageUrl) || ! is_string($quality) || preg_match('/^\d{3,4}p$/', $quality) !== 1
            || $this->approvedSiteUrl($sourceUrl, '/movie/') === null
            || $this->approvedSiteUrl($downloadPageUrl, '/download/movie/') === null) {
            throw new RuntimeException('The QFilm download selection is invalid. Search again and select a quality.');
        }

        $response = $this->getPage($downloadPageUrl);
        $options = $this->qualityOptions($this->document($response));
        $selected = collect($options)->first(fn (array $option): bool => $option['quality'] === $quality);
        if (! is_array($selected)) {
            throw new RuntimeException('The selected QFilm quality is no longer available. Select the movie again.');
        }

        $hosts = array_values(array_unique(array_map('strtolower', [
            ...config('movie_imports.qfilm_download_hosts', []),
            ...config('movie_imports.qfilm_media_hosts', []),
        ])));

        return $validator->validate([
            'provider' => $this->providerId(),
            'url' => $selected['download_url'],
            'quality' => $quality,
            'server' => (string) parse_url($selected['download_url'], PHP_URL_HOST),
            'filename' => $this->filename((string) ($selection['title'] ?? 'Movie'), $quality),
            'referer' => $downloadPageUrl,
        ], $sourceUrl, $hosts, true, $importId);
    }

    /** @return list<array{quality: string, displayed_size: string, download_url: string}> */
    private function qualityOptions(\DOMDocument $document): array
    {
        $xpath = new \DOMXPath($document);
        $links = $xpath->query('//a[@href]');
        $options = [];
        if ($links === false) {
            return [];
        }

        foreach ($links as $link) {
            if (! $link instanceof \DOMElement) {
                continue;
            }
            $label = trim(preg_replace('/\s+/u', ' ', $link->textContent) ?? '');
            if (preg_match('/\b(\d{3,4}p)\b/i', $label, $match) !== 1) {
                continue;
            }
            $url = $this->approvedDownloadUrl($link->getAttribute('href'));
            if ($url === null) {
                continue;
            }
            $quality = strtolower($match[1]);
            if (isset($options[$quality])) {
                continue;
            }
            $size = preg_match('/(?:\d+(?:\.\d+)?\s*(?:GB|MB))/i', $label, $sizeMatch) === 1 ? $sizeMatch[0] : '';
            $options[$quality] = [
                'quality' => $quality,
                'displayed_size' => $size,
                'download_url' => $url,
            ];
        }

        uksort($options, fn (string $left, string $right): int => (int) $right <=> (int) $left);

        return array_values($options);
    }

    /** @return array<string, mixed>|null */
    private function movieJsonLd(\DOMDocument $document): ?array
    {
        $xpath = new \DOMXPath($document);
        $scripts = $xpath->query('//script[@type="application/ld+json"]');
        if ($scripts === false) {
            return null;
        }

        foreach ($scripts as $script) {
            try {
                $data = json_decode($script->textContent, true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                continue;
            }
            foreach ($this->jsonLdNodes($data) as $node) {
                $type = $node['@type'] ?? null;
                if (in_array('Movie', (array) $type, true)) {
                    return $node;
                }
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function jsonLdNodes(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        if (array_is_list($value)) {
            return array_merge(...array_map(fn (mixed $item): array => $this->jsonLdNodes($item), $value));
        }

        $nodes = [];
        if (isset($value['@type'])) {
            $nodes[] = $value;
        }
        foreach ($value as $key => $item) {
            if ($key !== '@type' && is_array($item)) {
                $nodes = [...$nodes, ...$this->jsonLdNodes($item)];
            }
        }

        return $nodes;
    }

    /** @param array<string, mixed> $movie */
    private function year(array $movie): ?int
    {
        foreach (['dateCreated', 'datePublished'] as $key) {
            if (preg_match('/\b((?:19|20)\d{2})\b/', (string) ($movie[$key] ?? ''), $match) === 1) {
                return (int) $match[1];
            }
        }

        return null;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (mixed $item): string => is_string($item) ? trim(strip_tags($item)) : '',
            is_array($value) ? $value : [$value],
        ))));
    }

    private function posterUrl(mixed $image): ?string
    {
        $value = is_string($image)
            ? $image
            : (is_array($image)
                ? (is_string($image[0] ?? null) ? $image[0] : (is_string($image['url'] ?? null) ? $image['url'] : null))
                : null);

        return $value === null ? null : $this->approvedSiteUrl($value, '/uploads/');
    }

    private function filename(string $title, string $quality): string
    {
        $safe = preg_replace('/[^\p{L}\p{N}._-]+/u', '.', trim($title)) ?: 'Movie';

        return mb_substr($safe, 0, 100).'.'.$quality.'.qfilm.mp4';
    }

    private function editorialDescription(mixed $description): string
    {
        if (! is_string($description)) {
            return '';
        }

        $text = html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '' || preg_match('/تحميل|مشاهدة.{0,40}(?:فيلم|movie)|جودة عالية|برابط مباشر|للكبار|\+18|مترجم للعربية|أونلاين|اونلاين|\bwatch online\b|\bdownload.{0,40}\bmovie\b|\bdirect link\b|\bhigh quality\b|\bblu-?ray\b|\b(?:360|480|720|1080)p\b/iu', $text) === 1) {
            return '';
        }

        return mb_substr($text, 0, 2000);
    }

    private function getPage(string $url, array $query = []): string
    {
        try {
            $response = Http::connectTimeout(5)->timeout(20)->withoutRedirecting()
                ->withHeaders(['Accept' => 'text/html,application/xhtml+xml'])
                ->get($url, $query);
        } catch (Throwable) {
            throw new RuntimeException('QFilm could not be reached. Try again later.');
        }

        if (! $response->successful() || strlen($response->body()) > 2_000_000) {
            throw new RuntimeException('QFilm returned an unavailable or invalid page.');
        }

        return $response->body();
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

    private function siteUrl(string $path): string
    {
        return rtrim((string) config('movie_imports.qfilm_site_url'), '/').$path;
    }

    private function approvedSiteUrl(string $url, string $pathPrefix): ?string
    {
        $resolved = $this->absoluteUrl($this->siteUrl('/'), $url);
        $parsed = parse_url($resolved);
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $path = (string) ($parsed['path'] ?? '');
        $approvedHosts = array_map('strtolower', config('movie_imports.qfilm_site_hosts', []));

        return is_array($parsed) && strtolower((string) ($parsed['scheme'] ?? '')) === 'https'
            && ! isset($parsed['user']) && ! isset($parsed['pass']) && ! isset($parsed['port'])
            && in_array($host, $approvedHosts, true)
            && str_starts_with($path, $pathPrefix)
            && preg_match('/[\r\n]/', $resolved) !== 1
                ? $resolved
                : null;
    }

    private function approvedDownloadUrl(string $url): ?string
    {
        $resolved = $this->absoluteUrl($this->siteUrl('/'), $url);
        $parsed = parse_url($resolved);
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $approvedHosts = array_map('strtolower', config('movie_imports.qfilm_download_hosts', []));

        return is_array($parsed) && strtolower((string) ($parsed['scheme'] ?? '')) === 'https'
            && ! isset($parsed['user']) && ! isset($parsed['pass']) && ! isset($parsed['port'])
            && in_array($host, $approvedHosts, true)
            && preg_match('~^/dl/[A-Za-z0-9_-]+$~', (string) ($parsed['path'] ?? '')) === 1
                ? $resolved
                : null;
    }

    private function absoluteUrl(string $base, string $url): string
    {
        if (str_starts_with($url, 'https://')) {
            return $url;
        }

        return rtrim($base, '/').'/'.ltrim($url, '/');
    }
}
