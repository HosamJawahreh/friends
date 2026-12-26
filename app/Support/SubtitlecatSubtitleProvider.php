<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

class SubtitlecatSubtitleProvider implements SubtitleSearchProvider
{
    private const SEARCH_URL = 'https://www.subtitlecat.com/index.php';

    private const MAX_DOWNLOAD_BYTES = 25_000_000;

    private const MAX_DETAIL_PAGES = 3;

    private const LANGUAGE_CODES = [
        'ar' => 'Arabic',
        'en' => 'English',
        'fr' => 'French',
        'de' => 'German',
        'es' => 'Spanish',
        'it' => 'Italian',
        'pt' => 'Portuguese',
        'ru' => 'Russian',
        'tr' => 'Turkish',
        'hi' => 'Hindi',
        'ja' => 'Japanese',
        'ko' => 'Korean',
        'zh' => 'Chinese',
        'nl' => 'Dutch',
        'sv' => 'Swedish',
        'pl' => 'Polish',
        'he' => 'Hebrew',
        'el' => 'Greek',
        'id' => 'Indonesian',
        'th' => 'Thai',
        'uk' => 'Ukrainian',
        'fa' => 'Persian',
        'ro' => 'Romanian',
        'cs' => 'Czech',
        'hu' => 'Hungarian',
        'da' => 'Danish',
        'fi' => 'Finnish',
        'no' => 'Norwegian',
        'sr' => 'Serbian',
        'hr' => 'Croatian',
        'bn' => 'Bengali',
        'ur' => 'Urdu',
        'vi' => 'Vietnamese',
        'ms' => 'Malay',
    ];

    public function __construct(
        private SubtitleProviderRateLimiter $rateLimiter,
        private SubtitleReleaseMatcher $releaseMatcher,
    ) {}

    public function code(): string
    {
        return 'subtitlecat';
    }

    public function name(): string
    {
        return 'SubtitleCat';
    }

    public function prepareSearch(SubtitleSearchQuery $query): array
    {
        if (! config('services.subtitle_search.providers.subtitlecat.enabled', false)) {
            return ['status' => 'disabled'];
        }

        $search = trim($query->title.($query->year === null ? '' : ' '.$query->year));
        if ($query->seasonNumber !== null && $query->episodeNumber !== null) {
            $search .= sprintf(' S%02dE%02d', $query->seasonNumber, $query->episodeNumber);
        }

        $timeoutSeconds = $query->remainingTimeoutSeconds(
            (int) config('services.subtitle_search.timeout_seconds', 5),
        );
        if ($timeoutSeconds === 0 || ! $this->rateLimiter->wait($this->code(), $query->deadlineAt)) {
            return ['status' => 'unavailable'];
        }

        return [
            'url' => self::SEARCH_URL,
            'query' => ['search' => $search],
            'headers' => ['User-Agent' => 'FriendsTV subtitle search'],
            'timeout' => $timeoutSeconds,
        ];
    }

    public function candidatesFromResponse(
        SubtitleSearchQuery $query,
        Response|Throwable $response,
    ): array {
        if ($response instanceof Throwable) {
            Log::notice('SubtitleCat search request failed.', ['exception' => $response::class]);

            return ['status' => 'unavailable', 'results' => []];
        }

        if (! $response->successful()) {
            Log::notice('SubtitleCat search returned a non-success response.', [
                'http_status' => $response->status(),
            ]);

            return ['status' => 'unavailable', 'results' => []];
        }

        $results = $this->searchResultPages($response->body(), $query);
        if ($results === []) {
            return ['status' => 'no_match', 'results' => []];
        }

        $detailPages = array_slice($results, 0, self::MAX_DETAIL_PAGES);
        foreach ($detailPages as $index => $result) {
            if (! $this->rateLimiter->wait($this->code(), $query->deadlineAt)) {
                return ['status' => 'unavailable', 'results' => []];
            }
            $detailPages[$index]['request_index'] = $index;
        }

        $remainingTimeout = $query->remainingTimeoutSeconds(
            (int) config('services.subtitle_search.timeout_seconds', 5),
        );
        if ($remainingTimeout === 0) {
            return ['status' => 'unavailable', 'results' => []];
        }

        $partial = count($results) > self::MAX_DETAIL_PAGES;
        try {
            $responses = Http::pool(function (Pool $pool) use ($detailPages, $remainingTimeout): array {
                $requests = [];
                foreach ($detailPages as $page) {
                    $requests[] = $pool->as((string) $page['request_index'])
                        ->connectTimeout(3)
                        ->timeout($remainingTimeout)
                        ->withoutRedirecting()
                        ->get($page['url']);
                }

                return $requests;
            }, concurrency: 2);
        } catch (Throwable $exception) {
            Log::notice('SubtitleCat detail-page requests could not be completed.', [
                'exception' => $exception::class,
            ]);

            return ['status' => 'unavailable', 'results' => []];
        }

        $candidates = [];
        foreach ($detailPages as $index => $page) {
            $detail = $responses[(string) $index] ?? null;
            if ($detail instanceof Throwable) {
                Log::notice('SubtitleCat detail-page request failed.', [
                    'exception' => $detail::class,
                ]);
                $partial = true;

                continue;
            }
            if (! $detail instanceof Response || ! $detail->successful()) {
                if ($detail instanceof Response) {
                    Log::notice('SubtitleCat detail page returned a non-success response.', [
                        'http_status' => $detail->status(),
                    ]);
                }
                $partial = true;

                continue;
            }

            array_push($candidates, ...$this->downloadCandidates($detail->body(), $page, $query));
        }

        return [
            'status' => $candidates !== [] ? 'available' : ($partial ? 'unavailable' : 'no_match'),
            'results' => $candidates,
            'partial' => $partial,
        ];
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array{contents: string, extension: 'srt'|'vtt'}|null
     */
    public function downloadCandidate(array $candidate, ?int $seasonNumber, ?int $episodeNumber): ?array
    {
        $url = is_string($candidate['url'] ?? null) ? $this->approvedUrl($candidate['url']) : null;
        $filename = is_string($candidate['filename'] ?? null) ? basename($candidate['filename']) : null;
        if ($url === null || $filename === null) {
            return null;
        }

        try {
            $response = Http::connectTimeout(3)
                ->timeout(20)
                ->withoutRedirecting()
                ->get($url);
        } catch (Throwable $exception) {
            Log::notice('SubtitleCat subtitle download failed.', ['exception' => $exception::class]);

            return null;
        }

        $contents = $response->body();
        if (! $response->successful() || $contents === '' || strlen($contents) > self::MAX_DOWNLOAD_BYTES) {
            Log::notice('SubtitleCat subtitle download returned an invalid response.', [
                'http_status' => $response->status(),
                'content_length' => strlen($contents),
            ]);

            return null;
        }

        $extension = $this->subtitleExtension($filename, $contents);
        if ($extension === null && str_starts_with($contents, "PK\x03\x04")) {
            $archiveEntry = $this->subtitleFromArchive($contents, $seasonNumber, $episodeNumber);
            if ($archiveEntry !== null) {
                $contents = $archiveEntry['contents'];
                $extension = $archiveEntry['extension'];
            }
        }
        if ($extension === null) {
            return null;
        }

        $language = is_string($candidate['language'] ?? null) ? $candidate['language'] : '';
        $contents = SubtitleText::toUtf8($contents, $language);
        if ($contents === null || ! $this->containsSubtitleCues($contents, $extension)
            || ($language === 'ar' && ! SubtitleText::containsArabic($contents))) {
            return null;
        }

        return ['contents' => $contents, 'extension' => $extension];
    }

    /**
     * @return list<array{url: string, title: string, release_name: string}>
     */
    private function searchResultPages(string $html, SubtitleSearchQuery $query): array
    {
        $document = $this->document($html);
        if ($document === null) {
            return [];
        }

        $xpath = new DOMXPath($document);
        $anchors = $xpath->query('//a[contains(@href, "/subs/")]');
        if ($anchors === false) {
            return [];
        }

        $pages = [];
        foreach ($anchors as $anchor) {
            if (! $anchor instanceof DOMElement) {
                continue;
            }

            $url = $this->approvedUrl($anchor->getAttribute('href'), self::SEARCH_URL);
            if ($url === null) {
                continue;
            }

            $context = $this->contextText($anchor, $xpath);
            if (! $this->matchesMedia($context.' '.$anchor->getAttribute('href'), $query)) {
                continue;
            }

            $pages[$url] = [
                'url' => $url,
                'title' => mb_substr(trim($anchor->textContent), 0, 180),
                'release_name' => mb_substr($context, 0, 180),
            ];
            if (count($pages) >= 10) {
                break;
            }
        }

        return array_values($pages);
    }

    /**
     * @param  array{url: string, title: string, release_name: string}  $page
     * @return list<array<string, mixed>>
     */
    private function downloadCandidates(string $html, array $page, SubtitleSearchQuery $query): array
    {
        $document = $this->document($html);
        if ($document === null) {
            return [];
        }

        $xpath = new DOMXPath($document);
        $links = $xpath->query('//a[starts-with(@id, "download_")]');
        if ($links === false) {
            return [];
        }

        $pageText = mb_strtolower($document->textContent);
        $translationType = str_contains($pageText, 'translated from')
            || str_contains($pageText, 'machine translated')
                ? 'machine_translated'
                : null;
        $candidates = [];
        foreach ($links as $link) {
            if (! $link instanceof DOMElement) {
                continue;
            }

            $languageCode = $this->languageCodeFromLink($link);
            $url = $this->approvedUrl($link->getAttribute('href'), $page['url']);
            if ($languageCode === null || $url === null
                || ($query->languageCode !== null && $languageCode !== strtolower($query->languageCode))) {
                continue;
            }

            $candidates[] = [
                'provider' => 'SubtitleCat',
                'language' => $languageCode,
                'language_label' => self::LANGUAGE_CODES[$languageCode],
                'release_name' => $page['release_name'],
                'uploader' => null,
                'filename' => basename((string) parse_url($url, PHP_URL_PATH)),
                'url' => $url,
                'identity_match' => null,
                'episode_match' => true,
                'release_compatible' => $this->releaseMatcher->hasFeatures($query->releaseName)
                    ? $this->releaseMatcher->matches($query->releaseName, $page['release_name'])
                    : null,
                'format_valid' => in_array(
                    strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION)),
                    ['srt', 'vtt'],
                    true,
                ),
                'translation_type' => $translationType,
            ];
        }

        return $candidates;
    }

    private function matchesMedia(string $text, SubtitleSearchQuery $query): bool
    {
        $haystack = $this->normalizeTitle($text);
        $title = $this->normalizeTitle($query->title);
        if ($title === '' || ! str_contains($haystack, $title)) {
            return false;
        }

        if ($query->seasonNumber !== null && $query->episodeNumber !== null) {
            return preg_match(
                '/(?<![a-z0-9])s0*'.preg_quote((string) $query->seasonNumber, '/')
                    .'[ ._-]*e0*'.preg_quote((string) $query->episodeNumber, '/').'(?!\d)/i',
                $text,
            ) === 1 || preg_match(
                '/season\D{0,4}0*'.preg_quote((string) $query->seasonNumber, '/')
                    .'\D+episode\D{0,4}0*'.preg_quote((string) $query->episodeNumber, '/').'(?!\d)/i',
                $text,
            ) === 1 || preg_match(
                '/(?<!\d)0*'.preg_quote((string) $query->seasonNumber, '/')
                    .'\s*x\s*0*'.preg_quote((string) $query->episodeNumber, '/').'(?!\d)/i',
                $text,
            ) === 1;
        }

        return $query->year === null
            || preg_match('/(?<!\d)'.preg_quote((string) $query->year, '/').'(?!\d)/', $text) === 1;
    }

    private function normalizeTitle(string $value): string
    {
        return Str::of(Str::ascii(mb_strtolower($value)))
            ->replaceMatches('/[^a-z0-9]+/', '')
            ->toString();
    }

    private function contextText(DOMElement $anchor, DOMXPath $xpath): string
    {
        foreach (['ancestor::tr[1]', 'ancestor::li[1]', 'ancestor::div[1]'] as $query) {
            $nodes = $xpath->query($query, $anchor);
            if ($nodes !== false && $nodes->length > 0) {
                return trim(preg_replace('/\s+/u', ' ', $nodes->item(0)?->textContent ?? '') ?? '');
            }
        }

        return trim(preg_replace('/\s+/u', ' ', $anchor->textContent) ?? '');
    }

    private function languageCodeFromLink(DOMElement $link): ?string
    {
        $id = mb_strtolower($link->getAttribute('id'));
        $suffix = str_starts_with($id, 'download_') ? substr($id, strlen('download_')) : '';
        $aliases = [
            'ara' => 'ar',
            'eng' => 'en',
            'rus' => 'ru',
            'tur' => 'tr',
            'fre' => 'fr',
            'fra' => 'fr',
            'ger' => 'de',
            'deu' => 'de',
            'spa' => 'es',
            'ita' => 'it',
            'por' => 'pt',
            'hin' => 'hi',
            'jpn' => 'ja',
            'kor' => 'ko',
            'zho' => 'zh',
            'chi' => 'zh',
        ];
        $code = $aliases[$suffix] ?? $suffix;

        return array_key_exists($code, self::LANGUAGE_CODES) ? $code : null;
    }

    private function approvedUrl(string $url, string $baseUrl = self::SEARCH_URL): ?string
    {
        $url = trim($url);
        if ($url === '' || str_starts_with($url, '//')) {
            return null;
        }

        $resolved = $url;
        if (str_starts_with($url, '/')) {
            $base = parse_url($baseUrl);
            if (! is_array($base) || ! is_string($base['host'] ?? null)) {
                return null;
            }
            $resolved = 'https://'.$base['host'].$url;
        }

        $parsed = parse_url($resolved);

        return is_array($parsed)
            && strtolower((string) ($parsed['scheme'] ?? '')) === 'https'
            && in_array(strtolower((string) ($parsed['host'] ?? '')), ['subtitlecat.com', 'www.subtitlecat.com'], true)
            && ! isset($parsed['user']) && ! isset($parsed['pass'])
            && (! isset($parsed['port']) || (int) $parsed['port'] === 443)
                ? $resolved
                : null;
    }

    private function document(string $html): ?DOMDocument
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded ? $document : null;
    }

    private function subtitleExtension(string $filename, string $contents): ?string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return in_array($extension, ['srt', 'vtt'], true)
            ? $extension
            : (str_starts_with(ltrim($contents), 'WEBVTT')
                ? 'vtt'
                : (preg_match('/\d{2}:\d{2}:\d{2}[,.]\d{3}\s+-->/m', $contents) === 1 ? 'srt' : null));
    }

    private function containsSubtitleCues(string $contents, string $extension): bool
    {
        return $extension === 'vtt'
            ? str_starts_with(ltrim($contents), 'WEBVTT') && preg_match('/\d{2}:\d{2}\.\d{3}\s+-->/m', $contents) === 1
            : preg_match('/\d{2}:\d{2}:\d{2}[,.]\d{3}\s+-->/m', $contents) === 1;
    }

    /** @return array{contents: string, extension: 'srt'|'vtt'}|null */
    private function subtitleFromArchive(string $contents, ?int $seasonNumber, ?int $episodeNumber): ?array
    {
        if (! class_exists(ZipArchive::class)) {
            Log::warning('SubtitleCat returned a subtitle archive but the PHP ZIP extension is unavailable.');

            return null;
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'subtitlecat-');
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
                    if (! is_string($filename) || ! in_array(
                        strtolower(pathinfo($filename, PATHINFO_EXTENSION)),
                        ['srt', 'vtt'],
                        true,
                    )) {
                        continue;
                    }
                    if ($seasonNumber !== null && $episodeNumber !== null
                        && preg_match('/\bS(?<season>\d{1,2})E(?<episode>\d{1,3})\b/i', $filename, $match) === 1
                        && ((int) $match['season'] !== $seasonNumber || (int) $match['episode'] !== $episodeNumber)) {
                        continue;
                    }

                    $entries[] = ['index' => $index, 'filename' => $filename];
                }

                if (count($entries) !== 1) {
                    return null;
                }

                $stat = $archive->statIndex($entries[0]['index']);
                if (! is_array($stat) || (int) ($stat['size'] ?? 0) > self::MAX_DOWNLOAD_BYTES) {
                    return null;
                }

                $entryContents = $archive->getFromIndex($entries[0]['index']);
                $extension = strtolower(pathinfo($entries[0]['filename'], PATHINFO_EXTENSION));
                if (! is_string($entryContents)) {
                    return null;
                }

                return ['contents' => $entryContents, 'extension' => $extension];
            } finally {
                $archive->close();
            }
        } finally {
            if (is_file($temporaryPath) && ! unlink($temporaryPath)) {
                Log::warning('A temporary SubtitleCat archive could not be removed.', [
                    'temporary_path' => $temporaryPath,
                ]);
            }
        }
    }
}
