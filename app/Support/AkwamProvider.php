<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class AkwamProvider implements MovieSourceProvider
{
    private const MAX_RESULTS = 20;

    public function __construct(private CinemetaMetadataEnricher $cinemeta) {}

    public function providerId(): string
    {
        return 'Akwam';
    }

    /** @return list<array<string, mixed>> */
    public function search(string $query): array
    {
        $response = $this->getPage($this->siteUrl('/'), ['s' => $query]);
        $document = $this->document($response);
        $xpath = new \DOMXPath($document);
        $cards = $xpath->query('//li[contains(concat(" ", normalize-space(@class), " "), " video-grid ")]');
        $urls = [];

        if ($cards !== false) {
            foreach ($cards as $card) {
                if (! $card instanceof \DOMElement) {
                    continue;
                }
                $cardXpath = new \DOMXPath($card->ownerDocument);
                $href = $cardXpath->query('.//a[@href]', $card)?->item(0);
                $titleNode = $cardXpath->query('.//h2[contains(concat(" ", normalize-space(@class), " "), " title ")]//a', $card)?->item(0);
                $durationNode = $cardXpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " duration ")]', $card)?->item(0);
                if (! $href instanceof \DOMElement) {
                    continue;
                }
                $sourceUrl = $this->approvedSiteUrl($href->getAttribute('href'), '/ar/video/watch-');
                if ($sourceUrl === null) {
                    continue;
                }
                $title = $titleNode instanceof \DOMElement ? trim($titleNode->textContent) : '';
                $duration = $durationNode instanceof \DOMElement ? trim($durationNode->textContent) : '';
                $urls[$sourceUrl] = ['title' => $title, 'duration' => $duration];
                if (count($urls) >= self::MAX_RESULTS) {
                    break;
                }
            }
        }

        $results = [];
        foreach ($urls as $sourceUrl => $card) {
            try {
                $movie = $this->movie($sourceUrl, $card['title'], $card['duration']);
                if ($movie !== null) {
                    $results[] = $this->cinemeta->enrich($movie, $this->providerId());
                }
            } catch (RuntimeException) {
                // A malformed detail page should not hide other valid search cards.
            }
        }

        return $results;
    }

    /** @param array<string, mixed> $selection @return array<string, mixed> */
    public function resolveDownload(array $selection, string $sourceUrl, MediaResponseUrlValidator $validator, ?int $importId = null): array
    {
        $downloadPageUrl = $selection['download_page_url'] ?? null;
        $quality = $selection['quality'] ?? null;
        if (! is_string($downloadPageUrl) || ! is_string($quality) || preg_match('/^\d{3,4}p$/', $quality) !== 1
            || $this->approvedSiteUrl($sourceUrl, '/ar/video/watch-') === null
            || $this->approvedPlayerUrl($downloadPageUrl) === null) {
            throw new RuntimeException('The Akwam download selection is invalid. Search again and select a quality.');
        }

        $response = $this->getPage($downloadPageUrl);
        $options = $this->qualityOptions($this->document($response));
        $selected = collect($options)->first(fn (array $option): bool => $option['quality'] === $quality);
        if (! is_array($selected)) {
            throw new RuntimeException('The selected Akwam quality is no longer available. Select the movie again.');
        }

        return $validator->validate([
            'provider' => $this->providerId(),
            'url' => $selected['download_url'],
            'quality' => $quality,
            'server' => (string) parse_url($selected['download_url'], PHP_URL_HOST),
            'filename' => $this->filename((string) ($selection['title'] ?? 'Movie'), $quality),
            'referer' => $downloadPageUrl,
        ], $sourceUrl, $this->mediaHosts(), true, $importId, (array) config('movie_imports.akwam_media_host_patterns', []));
    }

    /** @return array<string, mixed>|null */
    private function movie(string $sourceUrl, string $cardTitle, string $cardDuration): ?array
    {
        $detailResponse = $this->getPage($sourceUrl);
        $document = $this->document($detailResponse);
        $title = $this->cleanTitle($cardTitle);
        if ($title === '') {
            $title = $this->cleanTitle($this->metaContent($document, 'og:title'));
        }
        if ($title === '') {
            return null;
        }

        $externalId = $this->externalId($sourceUrl);
        if ($externalId === null) {
            return null;
        }
        $embedUrl = $this->metaContent($document, 'og:video:url');
        if ($embedUrl === '') {
            $embedUrl = $this->iframeSource($document);
        }
        $embedUrl = $this->approvedEmbedUrl($embedUrl);
        if ($embedUrl === null) {
            return null;
        }

        $playerUrl = $this->playerUrl($embedUrl);
        if ($playerUrl === null) {
            return null;
        }
        $playerResponse = $this->getPage($playerUrl);
        $qualities = array_map(fn (array $quality): array => [
            'quality' => $quality['quality'],
            'displayed_size' => '',
            'download_page_url' => $playerUrl,
            'provider' => $this->providerId(),
        ], $this->qualityOptions($this->document($playerResponse)));

        $year = $this->year($title);
        $description = $this->editorialDescription($this->metaContent($document, 'description'));

        return [
            'provider' => $this->providerId(),
            'external_id' => $externalId,
            'title' => $title,
            'original_title' => $title,
            'year' => $year,
            'type' => 'movie',
            'description' => $description,
            'poster_url' => $this->posterUrl($this->metaContent($document, 'og:image')),
            'genres' => [],
            'duration' => $this->duration($cardDuration),
            'source_url' => $sourceUrl,
            'download_page_url' => $playerUrl,
            'quality_options' => $qualities,
        ];
    }

    private function playerUrl(string $embedUrl): ?string
    {
        $embedResponse = $this->getPage($embedUrl);
        $albaUrl = $this->approvedAlbaPlayerUrl($this->iframeSource($this->document($embedResponse)));
        if ($albaUrl === null) {
            return null;
        }

        $albaResponse = $this->getPage($albaUrl);
        $playerUrl = $this->approvedPlayerUrl($this->iframeSource($this->document($albaResponse)));

        return $playerUrl;
    }

    /** @return list<array{quality: string, download_url: string}> */
    private function qualityOptions(\DOMDocument $document): array
    {
        $xpath = new \DOMXPath($document);
        $scripts = $xpath->query('//script');
        $options = [];
        if ($scripts === false) {
            return [];
        }

        foreach ($scripts as $script) {
            if (! $script instanceof \DOMElement) {
                continue;
            }
            $matchCount = preg_match_all(
                '~file\s*:\s*(["\'])(.*?)\1\s*,\s*label\s*:\s*(["\'])(.*?)\3~s',
                $script->textContent,
                $matches,
                PREG_SET_ORDER,
            );
            if ($matchCount === 0) {
                continue;
            }
            foreach ($matches as $match) {
                if (preg_match('/\b(\d{3,4}p)\b/i', $match[4], $qualityMatch) !== 1) {
                    continue;
                }
                $quality = strtolower($qualityMatch[1]);
                $downloadUrl = $this->approvedMediaUrl($match[2]);
                if ($downloadUrl !== null && ! isset($options[$quality])) {
                    $options[$quality] = [
                        'quality' => $quality,
                        'download_url' => $downloadUrl,
                    ];
                }
            }
        }

        uksort($options, fn (string $left, string $right): int => (int) $right <=> (int) $left);

        return array_values($options);
    }

    private function metaContent(\DOMDocument $document, string $property): string
    {
        $xpath = new \DOMXPath($document);
        $attribute = $property === 'description'
            ? '//meta[@name="description"]/@content'
            : '//meta[@property="'.$property.'"]/@content';
        $nodes = $xpath->query($attribute);

        return $nodes !== false && $nodes->length > 0 ? trim((string) $nodes->item(0)?->nodeValue) : '';
    }

    private function iframeSource(\DOMDocument $document): string
    {
        $xpath = new \DOMXPath($document);
        $nodes = $xpath->query('//iframe[@src]/@src');

        return $nodes !== false && $nodes->length > 0 ? trim((string) $nodes->item(0)?->nodeValue) : '';
    }

    private function cleanTitle(string $title): string
    {
        $title = html_entity_decode(trim($title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = preg_replace('/^مشاهدة\s+(?:فيلم\s+)?/u', '', $title) ?? $title;
        $title = preg_replace('/\s+(?:مترجم|ترجم).*$/u', '', $title) ?? $title;
        $title = preg_replace('/\s+[–-]\s*(?:اكوام|أكوام).*$/u', '', $title) ?? $title;

        return trim($title);
    }

    private function externalId(string $sourceUrl): ?string
    {
        $path = (string) parse_url($sourceUrl, PHP_URL_PATH);
        if (preg_match('/akoam-(\d+)/i', $path, $match) === 1) {
            return $match[1];
        }

        $externalId = basename($path);

        return preg_match('/^[A-Za-z0-9_-]+$/', $externalId) === 1 ? $externalId : null;
    }

    private function year(string $title): ?int
    {
        return preg_match('/\b((?:19|20)\d{2})\b/', $title, $match) === 1 ? (int) $match[1] : null;
    }

    private function duration(string $duration): ?string
    {
        if (preg_match('/^(\d{1,2}):(\d{2}):(\d{2})$/', trim($duration), $match) !== 1) {
            return null;
        }

        return sprintf('PT%dH%dM%dS', (int) $match[1], (int) $match[2], (int) $match[3]);
    }

    private function editorialDescription(string $description): string
    {
        $description = html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $description = trim(preg_replace('/\s+/u', ' ', $description) ?? '');
        if ($description === '' || preg_match('/افضل موقع|مشاهدة الافلام|أفضل موقع/u', $description) === 1) {
            return '';
        }

        return mb_substr($description, 0, 2000);
    }

    private function posterUrl(string $url): ?string
    {
        return $this->approvedPosterUrl($url);
    }

    private function filename(string $title, string $quality): string
    {
        $safe = preg_replace('/[^\p{L}\p{N}._-]+/u', '.', trim($title)) ?: 'Movie';

        return mb_substr($safe, 0, 100).'.'.$quality.'.akwam.mp4';
    }

    private function getPage(string $url, array $query = []): string
    {
        try {
            $response = Http::connectTimeout(5)->timeout(20)->withoutRedirecting()
                ->withHeaders(['Accept' => 'text/html,application/xhtml+xml'])
                ->get($url, $query);
        } catch (Throwable) {
            throw new RuntimeException('Akwam could not be reached. Try again later.');
        }

        if (! $response->successful() || strlen($response->body()) > 2_000_000) {
            throw new RuntimeException('Akwam returned an unavailable or invalid page.');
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
        return rtrim((string) config('movie_imports.akwam_site_url'), '/').$path;
    }

    private function approvedSiteUrl(string $url, string $pathPrefix): ?string
    {
        return $this->approvedUrl($url, (array) config('movie_imports.akwam_site_hosts', []), $pathPrefix);
    }

    private function approvedEmbedUrl(string $url): ?string
    {
        return $this->approvedUrl($url, (array) config('movie_imports.akwam_site_hosts', []), '/embed/');
    }

    private function approvedAlbaPlayerUrl(string $url): ?string
    {
        return $this->approvedUrl($url, (array) config('movie_imports.akwam_albaplayer_hosts', []), '/albaplayer/');
    }

    private function approvedPlayerUrl(string $url): ?string
    {
        return $this->approvedUrl($url, (array) config('movie_imports.akwam_player_hosts', []), '/embed-');
    }

    private function approvedPosterUrl(string $url): ?string
    {
        return $this->approvedUrl($url, (array) config('movie_imports.akwam_site_hosts', []), '/wp-content/uploads/');
    }

    private function approvedMediaUrl(string $url): ?string
    {
        return $this->approvedUrl(
            $url,
            $this->mediaHosts(),
            '/',
            (array) config('movie_imports.akwam_media_host_patterns', []),
        );
    }

    /** @return list<string> */
    private function mediaHosts(): array
    {
        return array_values(array_unique(array_map('strtolower', (array) config('movie_imports.akwam_media_hosts', []))));
    }

    /** @param list<string> $approvedHosts */
    private function approvedUrl(string $url, array $approvedHosts, string $pathPrefix, ?array $hostPatterns = null): ?string
    {
        $resolved = $this->absoluteUrl($this->siteUrl('/'), $url);
        $parsed = parse_url($resolved);
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $path = (string) ($parsed['path'] ?? '');
        $approvedHosts = array_map('strtolower', $approvedHosts);

        $hostApproved = in_array($host, $approvedHosts, true)
            || collect($hostPatterns ?? [])
                ->contains(fn (mixed $pattern): bool => is_string($pattern) && preg_match($pattern, $host) === 1);

        return is_array($parsed) && strtolower((string) ($parsed['scheme'] ?? '')) === 'https'
            && ! isset($parsed['user']) && ! isset($parsed['pass']) && ! isset($parsed['port'])
            && $hostApproved
            && str_starts_with($path, $pathPrefix)
            && preg_match('/[\r\n]/', $resolved) !== 1
                ? $resolved
                : null;
    }

    private function absoluteUrl(string $base, string $url): string
    {
        if (str_starts_with($url, 'https://')) {
            return $url;
        }
        if (str_starts_with($url, '//')) {
            return 'https:'.$url;
        }

        return rtrim($base, '/').'/'.ltrim($url, '/');
    }
}
