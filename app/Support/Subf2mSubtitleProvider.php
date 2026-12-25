<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZipArchive;

class Subf2mSubtitleProvider implements SubtitleProvider
{
    private const SITE_URL = 'https://subf2m.co';

    private const CDN_HOST = 'isubcdn.com';

    private const MAX_RESPONSE_BYTES = 25_000_000;

    private const MAX_PAGE_BYTES = 5_000_000;

    public const CACHE_HOURS = 6;

    private const USER_AGENT = 'FriendsTV/1.0 (authorized subtitle client)';

    /**
     * @return array{
     *     path: string|null,
     *     status: 'attached'|'no_match'|'not_configured'|'unavailable',
     *     metadata?: array{provider: string, release?: string, uploader?: string}
     * }
     */
    public function downloadBestMatch(
        string $title,
        ?int $year,
        ?string $imdbId,
        ?int $seasonNumber,
        ?int $episodeNumber,
        string $targetPath,
        ?string $releaseName = null,
        bool $refreshCache = false,
    ): array {
        if (trim($title) === '' || (($seasonNumber === null) !== ($episodeNumber === null))) {
            Log::notice('Subf2m subtitle search received incomplete title or episode details.', [
                'season' => $seasonNumber,
                'episode' => $episodeNumber,
            ]);

            return ['path' => null, 'status' => 'no_match'];
        }

        foreach (['srt', 'vtt'] as $extension) {
            $existingPath = $targetPath.'.ar.'.$extension;
            if (Storage::disk('local')->exists($existingPath)) {
                return ['path' => $existingPath, 'status' => 'attached'];
            }
        }

        $searchTitle = trim(preg_replace('/\s*\((?:19|20)\d{2}\)\s*$/', '', $title) ?? $title);
        $query = trim($searchTitle.' '.($year ?? ''));
        $searchHtml = $this->cachedPage(self::SITE_URL.'/subtitles/searchbytitle', ['query' => $query], $refreshCache);
        if ($searchHtml === null) {
            return ['path' => null, 'status' => 'unavailable'];
        }

        $searchXPath = $this->document($searchHtml);
        if ($searchXPath === null) {
            return ['path' => null, 'status' => 'unavailable'];
        }

        foreach ($this->titlePageUrls($searchXPath) as $titlePageUrl) {
            $titleHtml = $this->cachedPage($titlePageUrl, [], $refreshCache);
            if ($titleHtml === null) {
                continue;
            }

            $titleXPath = $this->document($titleHtml);
            if ($titleXPath === null || ! $this->pageMatchesRequest(
                $titleXPath,
                $title,
                $year,
                $imdbId,
                $seasonNumber !== null,
            )) {
                continue;
            }

            $subtitleListUrl = $titlePageUrl.'/arabic';
            $subtitleListHtml = $this->cachedPage($subtitleListUrl, [], $refreshCache);
            if ($subtitleListHtml === null) {
                continue;
            }

            $subtitleListXPath = $this->document($subtitleListHtml);
            if ($subtitleListXPath === null || ! $this->pageMatchesRequest(
                $subtitleListXPath,
                $title,
                $year,
                $imdbId,
                $seasonNumber !== null,
            )) {
                continue;
            }

            $entries = $this->subtitleEntries($subtitleListXPath);
            if (is_string($releaseName) && trim($releaseName) !== '') {
                usort(
                    $entries,
                    fn (array $left, array $right): int => $this->releaseScore($right['release'], $releaseName)
                        <=> $this->releaseScore($left['release'], $releaseName),
                );
            }

            foreach ($entries as $entry) {
                if (! $this->releaseMayMatchEpisode($entry['release'], $seasonNumber, $episodeNumber)) {
                    continue;
                }

                $download = $this->downloadEntry(
                    $entry,
                    $title,
                    $seasonNumber,
                    $episodeNumber,
                    $targetPath,
                    $refreshCache,
                );
                if ($download !== null) {
                    return $download;
                }
            }
        }

        return ['path' => null, 'status' => 'no_match'];
    }

    /** @return list<string> */
    private function titlePageUrls(DOMXPath $xpath): array
    {
        $nodes = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " byTitle ")]//a[starts-with(@href, "/subtitles/")]');
        if ($nodes === false) {
            return [];
        }

        $urls = [];
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            $url = $this->approvedSiteUrl($node->getAttribute('href'));
            if ($url !== null && preg_match('~^https://subf2m\.co/subtitles/[a-z0-9-]+$~i', $url) === 1) {
                $urls[] = $url;
            }
        }

        return array_slice(array_values(array_unique($urls)), 0, 12);
    }

    private function pageMatchesRequest(
        DOMXPath $xpath,
        string $title,
        ?int $year,
        ?string $imdbId,
        bool $isSeries,
    ): bool {
        $identity = $this->pageIdentity($xpath);
        if ($identity === null || $this->normalizeTitle($identity['title']) !== $this->normalizeTitle($title)) {
            return false;
        }

        if ($imdbId !== null && preg_match('/^tt\d+$/', $imdbId) === 1) {
            if ($identity['imdb_id'] !== $imdbId) {
                return false;
            }

            return $isSeries || $year === null || $identity['year'] === $year;
        }

        return $year === null || $identity['year'] === $year;
    }

    /**
     * @return array{title: string, year: int|null, imdb_id: string|null}|null
     */
    private function pageIdentity(DOMXPath $xpath): ?array
    {
        $titleNode = $xpath->query('//*[@itemprop="name"]')->item(0)
            ?? $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " header ")]/h1 | //div[contains(concat(" ", normalize-space(@class), " "), " header ")]/h2')->item(0);
        if (! $titleNode instanceof DOMNode) {
            return null;
        }

        $title = '';
        foreach ($titleNode->childNodes as $child) {
            if ($child instanceof DOMText) {
                $title .= ' '.$child->textContent;
            }
        }
        if (trim($title) === '') {
            $title = $titleNode->textContent;
        }
        $title = trim(preg_replace('/\bImdb\b/i', '', $title) ?? $title);

        $imdbId = null;
        $imdbNodes = $xpath->query('//a[contains(@href, "imdb.com/title/")]');
        if ($imdbNodes !== false && $imdbNodes->length > 0 && $imdbNodes->item(0) instanceof DOMElement
            && preg_match('~/title/(tt\d+)~', $imdbNodes->item(0)->getAttribute('href'), $match) === 1) {
            $imdbId = $match[1];
        }

        $year = null;
        $yearNodes = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " header ")]//li');
        if ($yearNodes !== false) {
            foreach ($yearNodes as $yearNode) {
                if (preg_match('/\bYear:\s*((?:19|20)\d{2})\b/i', $yearNode->textContent, $match) === 1) {
                    $year = (int) $match[1];

                    break;
                }
            }
        }

        return ['title' => $title, 'year' => $year, 'imdb_id' => $imdbId];
    }

    private function normalizeTitle(string $title): string
    {
        $title = mb_strtolower($title);
        $title = preg_replace('/\s*\((?:19|20)\d{2}\)\s*/u', ' ', $title) ?? $title;
        $title = preg_replace(
            '/[\s\-:–]*(?:(?:the\s+)?(?:first|second|third|fourth|fifth|sixth|seventh|eighth|ninth|tenth|\d+(?:st|nd|rd|th)?)\s+season|season\s+(?:\d+|first|second|third|fourth|fifth|sixth|seventh|eighth|ninth|tenth))\s*$/u',
            '',
            $title,
        ) ?? $title;
        $title = preg_replace('/[^\pL\pN]+/u', ' ', $title) ?? $title;

        return trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
    }

    /**
     * @return list<array{detail_url: string, release: string, uploader: string|null}>
     */
    private function subtitleEntries(DOMXPath $xpath): array
    {
        $items = $xpath->query('//ul[contains(concat(" ", normalize-space(@class), " "), " sublist ")]/li[contains(concat(" ", normalize-space(@class), " "), " item ")]');
        if ($items === false) {
            return [];
        }

        $entries = [];
        foreach ($items as $item) {
            if (! $item instanceof DOMElement) {
                continue;
            }
            $language = $xpath->query('.//span[contains(concat(" ", normalize-space(@class), " "), " language ")]', $item)->item(0);
            if (! $language instanceof DOMNode || mb_strtolower(trim($language->textContent)) !== 'arabic') {
                continue;
            }

            $releaseNodes = $xpath->query('.//ul[contains(concat(" ", normalize-space(@class), " "), " scrolllist ")]/li', $item);
            $releases = [];
            if ($releaseNodes !== false) {
                foreach ($releaseNodes as $releaseNode) {
                    if (trim($releaseNode->textContent) !== '') {
                        $releases[] = $this->normalizedText($releaseNode->textContent);
                    }
                }
            }
            if ($releases === []) {
                continue;
            }

            $downloadNode = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " download ")]', $item)->item(0);
            if (! $downloadNode instanceof DOMElement) {
                continue;
            }
            $detailUrl = $this->approvedSiteUrl($downloadNode->getAttribute('href'));
            if ($detailUrl === null || preg_match('~^https://subf2m\.co/subtitles/[a-z0-9-]+/arabic/\d+$~i', $detailUrl) !== 1) {
                continue;
            }

            $uploaderNode = $xpath->query('.//div[contains(concat(" ", normalize-space(@class), " "), " comment-col ")]//a', $item)->item(0);
            $entries[] = [
                'detail_url' => $detailUrl,
                'release' => implode(' ', $releases),
                'uploader' => $uploaderNode instanceof DOMNode ? $this->normalizedText($uploaderNode->textContent) : null,
            ];
        }

        return array_slice($entries, 0, 30);
    }

    private function releaseMayMatchEpisode(string $release, ?int $seasonNumber, ?int $episodeNumber): bool
    {
        if ($seasonNumber === null || $episodeNumber === null) {
            return true;
        }

        $episodeMatch = $this->episodeMatches($release, $seasonNumber, $episodeNumber);
        if ($episodeMatch !== null) {
            return $episodeMatch;
        }

        preg_match_all('/\bS(?<season>\d{1,2})(?!\d)/i', $release, $matches);
        $releaseSeasons = array_map('intval', $matches['season'] ?? []);

        return $releaseSeasons === [] || in_array($seasonNumber, $releaseSeasons, true);
    }

    private function episodeMatches(string $text, int $seasonNumber, int $episodeNumber): ?bool
    {
        preg_match_all(
            '/(?<![A-Z0-9])S(?<season>\d{1,2})[ ._-]*E(?<episode>\d{1,3})\b|\b(?<xseason>\d{1,2})x(?<xepisode>\d{1,3})\b|(?<![A-Z0-9])S(?<episode_season>\d{1,2})[ ._-]+Episode[ ._-]*(?<episode_number>\d{1,3})\b/i',
            $text,
            $matches,
            PREG_SET_ORDER,
        );
        if ($matches === []) {
            return null;
        }

        foreach ($matches as $match) {
            $candidateSeason = (int) ($match['season'] !== ''
                ? $match['season']
                : ($match['xseason'] !== '' ? $match['xseason'] : $match['episode_season']));
            $candidateEpisode = (int) ($match['episode'] !== ''
                ? $match['episode']
                : ($match['xepisode'] !== '' ? $match['xepisode'] : $match['episode_number']));
            if ($candidateSeason === $seasonNumber && $candidateEpisode === $episodeNumber) {
                return true;
            }
        }

        return false;
    }

    private function releaseScore(string $candidateRelease, string $sourceRelease): int
    {
        $candidateTokens = array_unique(preg_split('/[^a-z0-9]+/i', mb_strtolower($candidateRelease), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $sourceTokens = array_unique(preg_split('/[^a-z0-9]+/i', mb_strtolower($sourceRelease), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return count(array_intersect($candidateTokens, $sourceTokens));
    }

    /**
     * @param  array{detail_url: string, release: string, uploader: string|null}  $entry
     * @return array{path: string|null, status: 'attached'|'no_match'|'not_configured'|'unavailable', metadata?: array{provider: string, release?: string, uploader?: string}}|null
     */
    private function downloadEntry(
        array $entry,
        string $title,
        ?int $seasonNumber,
        ?int $episodeNumber,
        string $targetPath,
        bool $refreshCache,
    ): ?array {
        $detailHtml = $this->cachedPage($entry['detail_url'], [], $refreshCache);
        if ($detailHtml === null) {
            return null;
        }

        $xpath = $this->document($detailHtml);
        if ($xpath === null) {
            return null;
        }

        $identity = $this->pageIdentity($xpath);
        if ($identity === null || ($identity['title'] !== ''
            && $this->normalizeTitle($identity['title']) !== $this->normalizeTitle($title))) {
            return null;
        }

        $releaseNodes = $xpath->query('//li[contains(concat(" ", normalize-space(@class), " "), " release ")]/div');
        $releaseParts = [];
        if ($releaseNodes !== false) {
            foreach ($releaseNodes as $releaseNode) {
                if (trim($releaseNode->textContent) !== '') {
                    $releaseParts[] = $this->normalizedText($releaseNode->textContent);
                }
            }
        }
        $release = $releaseParts === [] ? $entry['release'] : implode(' ', $releaseParts);
        $uploaderNode = $xpath->query('//li[contains(concat(" ", normalize-space(@class), " "), " author ")]//a')->item(0);
        $uploader = $uploaderNode instanceof DOMNode ? $this->normalizedText($uploaderNode->textContent) : $entry['uploader'];
        if (! $this->releaseMayMatchEpisode($release, $seasonNumber, $episodeNumber)) {
            return null;
        }

        $downloadNodes = $xpath->query('//a[contains(concat(" ", normalize-space(@class), " "), " button ") and contains(., "Download Arabic Subtitle")]');
        if ($downloadNodes === false || $downloadNodes->length === 0 || ! $downloadNodes->item(0) instanceof DOMElement) {
            return null;
        }
        $downloadUrl = $this->approvedSiteUrl($downloadNodes->item(0)->getAttribute('href'));
        if ($downloadUrl === null || ! str_ends_with($downloadUrl, '/download')) {
            return null;
        }

        $download = $this->downloadResponse($downloadUrl);
        if ($download === null) {
            return null;
        }
        if (($download['status'] ?? null) === 'unavailable') {
            return ['path' => null, 'status' => 'unavailable'];
        }

        $file = $this->subtitleFile(
            $download['contents'],
            $release,
            $seasonNumber,
            $episodeNumber,
        );
        if ($file === null) {
            return null;
        }

        $utf8 = SubtitleText::toUtf8($file['contents']);
        if ($utf8 === null || ! SubtitleText::containsArabic($utf8)
            || ! $this->containsSubtitleCues($utf8, $file['extension'])) {
            return null;
        }

        $path = $targetPath.'.ar.'.$file['extension'];
        try {
            if (! Storage::disk('local')->put($path, $utf8)) {
                Log::warning('Subf2m subtitle could not be saved to private storage.', [
                    'season' => $seasonNumber,
                    'episode' => $episodeNumber,
                ]);

                return null;
            }
        } catch (Throwable $exception) {
            Log::warning('Subf2m subtitle could not be saved to private storage.', [
                'exception' => $exception::class,
                'season' => $seasonNumber,
                'episode' => $episodeNumber,
            ]);

            return null;
        }

        $metadata = ['provider' => 'Subf2m'];
        if ($release !== '') {
            $metadata['release'] = $release;
        }
        if (is_string($uploader) && $uploader !== '') {
            $metadata['uploader'] = $uploader;
        }

        return ['path' => $path, 'status' => 'attached', 'metadata' => $metadata];
    }

    /**
     * @return array{contents: string}|array{status: 'unavailable'}|null
     */
    private function downloadResponse(string $downloadUrl): ?array
    {
        try {
            $response = $this->throttledGet($downloadUrl);
            $location = $response->header('Location');
            if ($response->redirect() && is_string($location)) {
                $cdnUrl = $this->approvedCdnUrl($location);
                if ($cdnUrl === null) {
                    Log::notice('Subf2m subtitle download redirected outside the approved CDN host.');

                    return ['status' => 'unavailable'];
                }
                $response = $this->throttledGet($cdnUrl);
            }
        } catch (Throwable $exception) {
            Log::notice('Subf2m subtitle download request failed.', ['exception' => $exception::class]);

            return ['status' => 'unavailable'];
        }

        if (! $response->successful() || strlen($response->body()) > self::MAX_RESPONSE_BYTES) {
            Log::notice('Subf2m subtitle download returned an invalid response.', [
                'http_status' => $response->status(),
                'content_length' => strlen($response->body()),
            ]);

            return ['status' => 'unavailable'];
        }

        return ['contents' => $response->body()];
    }

    /**
     * @return array{contents: string, extension: 'srt'|'vtt'}|null
     */
    private function subtitleFile(
        string $contents,
        string $release,
        ?int $seasonNumber,
        ?int $episodeNumber,
    ): ?array {
        if (str_starts_with($contents, "PK\x03\x04")) {
            return $this->subtitleFromArchive($contents, $release, $seasonNumber, $episodeNumber);
        }

        $extension = $this->subtitleExtension('', $contents);
        if ($extension === null || ($seasonNumber !== null
            && $this->episodeMatches($release, $seasonNumber, $episodeNumber ?? 0) !== true)) {
            return null;
        }

        return ['contents' => $contents, 'extension' => $extension];
    }

    /**
     * @return array{contents: string, extension: 'srt'|'vtt'}|null
     */
    private function subtitleFromArchive(
        string $contents,
        string $release,
        ?int $seasonNumber,
        ?int $episodeNumber,
    ): ?array {
        if (! class_exists(ZipArchive::class)) {
            Log::warning('Subf2m returned a ZIP archive but the PHP ZIP extension is unavailable.');

            return null;
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'subf2m-');
        if ($temporaryPath === false) {
            return null;
        }

        try {
            if (file_put_contents($temporaryPath, $contents, LOCK_EX) === false) {
                return null;
            }

            $archive = new ZipArchive;
            if ($archive->open($temporaryPath) !== true) {
                return null;
            }

            try {
                $entries = [];
                for ($index = 0; $index < $archive->numFiles; $index++) {
                    $filename = $archive->getNameIndex($index);
                    if (! is_string($filename) || $this->subtitleExtension($filename, '') === null) {
                        continue;
                    }

                    $stat = $archive->statIndex($index);
                    if (! is_array($stat) || (int) ($stat['size'] ?? 0) > self::MAX_RESPONSE_BYTES) {
                        continue;
                    }

                    $entries[] = ['index' => $index, 'filename' => $filename];
                }

                $matchingEntries = $seasonNumber === null
                    ? $entries
                    : array_values(array_filter(
                        $entries,
                        fn (array $entry): bool => $this->episodeMatches(
                            $entry['filename'],
                            $seasonNumber,
                            $episodeNumber ?? 0,
                        ) === true,
                    ));
                if ($matchingEntries === [] && count($entries) === 1 && $seasonNumber !== null
                    && $this->episodeMatches($release, $seasonNumber, $episodeNumber ?? 0) === true) {
                    $matchingEntries = $entries;
                }
                if ($matchingEntries === []) {
                    return null;
                }

                usort($matchingEntries, static fn (array $left, array $right): int => (int) (strtolower(pathinfo($right['filename'], PATHINFO_EXTENSION)) === 'srt')
                    <=> (int) (strtolower(pathinfo($left['filename'], PATHINFO_EXTENSION)) === 'srt'));
                $selected = $matchingEntries[0];
                $entryContents = $archive->getFromIndex($selected['index']);
                $extension = strtolower(pathinfo($selected['filename'], PATHINFO_EXTENSION));
                if (! is_string($entryContents) || ! in_array($extension, ['srt', 'vtt'], true)) {
                    return null;
                }

                return ['contents' => $entryContents, 'extension' => $extension];
            } finally {
                $archive->close();
            }
        } finally {
            if (is_file($temporaryPath) && ! unlink($temporaryPath)) {
                Log::warning('A temporary Subf2m archive could not be removed.', ['temporary_path' => $temporaryPath]);
            }
        }
    }

    private function subtitleExtension(string $filename, string $contents): ?string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (in_array($extension, ['srt', 'vtt'], true)) {
            return $extension;
        }

        if (str_starts_with(ltrim($contents), 'WEBVTT')) {
            return 'vtt';
        }

        return preg_match('/\d{2}:\d{2}:\d{2}[,.]\d{3}\s+-->/m', $contents) === 1 ? 'srt' : null;
    }

    private function containsSubtitleCues(string $contents, string $extension): bool
    {
        return $extension === 'vtt'
            ? str_starts_with(ltrim($contents), 'WEBVTT') && preg_match('/\d{2}:\d{2}\.\d{3}\s+-->/m', $contents) === 1
            : preg_match('/\d{2}:\d{2}:\d{2}[,.]\d{3}\s+-->/m', $contents) === 1;
    }

    private function cachedPage(string $url, array $query = [], bool $refreshCache = false): ?string
    {
        $cacheKey = 'subf2m:page:'.hash('sha256', $url.'?'.http_build_query($query));
        $fetch = function () use ($url, $query): ?string {
            $response = $this->throttledGet($url, $query);
            if (! $response->successful() || strlen($response->body()) > self::MAX_PAGE_BYTES) {
                Log::notice('Subf2m page request returned an invalid response.', [
                    'http_status' => $response->status(),
                    'page_host' => parse_url($url, PHP_URL_HOST),
                ]);

                return null;
            }

            return $response->body();
        };

        try {
            return $refreshCache
                ? $fetch()
                : Cache::remember($cacheKey, now()->addHours(self::CACHE_HOURS), $fetch);
        } catch (Throwable $exception) {
            Log::notice('Subf2m page request could not be completed.', [
                'exception' => $exception::class,
                'page_host' => parse_url($url, PHP_URL_HOST),
            ]);

            return null;
        }
    }

    private function throttledGet(string $url, array $query = []): Response
    {
        return Cache::lock('subf2m:request-interval', 25)->block(30, function () use ($url, $query): Response {
            usleep(250_000);

            return Http::withUserAgent(self::USER_AGENT)
                ->connectTimeout(5)
                ->timeout(15)
                ->withoutRedirecting()
                ->get($url, $query);
        });
    }

    private function approvedSiteUrl(string $url): ?string
    {
        if (str_starts_with($url, '/')) {
            $url = self::SITE_URL.$url;
        }

        $parsed = parse_url($url);

        return is_array($parsed)
            && strtolower((string) ($parsed['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parsed['host'] ?? '')) === 'subf2m.co'
            && ! isset($parsed['user']) && ! isset($parsed['pass'])
            && (! isset($parsed['port']) || (int) $parsed['port'] === 443)
                ? $url
                : null;
    }

    private function approvedCdnUrl(string $url): ?string
    {
        if (str_starts_with($url, '/')) {
            return null;
        }

        $parsed = parse_url($url);

        return is_array($parsed)
            && strtolower((string) ($parsed['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parsed['host'] ?? '')) === self::CDN_HOST
            && ! isset($parsed['user']) && ! isset($parsed['pass'])
            && (! isset($parsed['port']) || (int) $parsed['port'] === 443)
                ? $url
                : null;
    }

    private function document(string $html): ?DOMXPath
    {
        $document = new DOMDocument;
        $previousSetting = libxml_use_internal_errors(true);
        try {
            if (! $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                return null;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousSetting);
        }

        return new DOMXPath($document);
    }

    private function normalizedText(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? $text);
    }
}
