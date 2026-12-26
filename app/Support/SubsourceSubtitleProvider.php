<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZipArchive;

class SubsourceSubtitleProvider implements SubtitleProvider, SubtitleSearchProvider
{
    public const CACHE_HOURS = 6;

    private const MAX_DOWNLOAD_BYTES = 25_000_000;

    private const MAX_TOTAL_EXTRACTED_BYTES = 25_000_000;

    private const MAX_ARCHIVE_ENTRIES = 500;

    private const MAX_SUBTITLE_PAGES = 10;

    private const MAX_INTERACTIVE_PAGES = 3;

    private const MAX_DOWNLOAD_ATTEMPTS = 10;

    private const MAX_API_ATTEMPTS = 3;

    public function __construct(
        private SubtitleReleaseMatcher $releaseMatcher,
        private SubtitleProviderRateLimiter $rateLimiter,
    ) {}

    public function code(): string
    {
        return 'subsource';
    }

    public function name(): string
    {
        return 'SubSource';
    }

    public function prepareSearch(SubtitleSearchQuery $query): array
    {
        if (! config('services.subtitle_search.providers.subsource.enabled', true)) {
            return ['status' => 'disabled'];
        }

        $apiKey = config('services.subsource.api_key');
        $baseUrl = $this->apiBaseUrl();
        if (! is_string($apiKey) || trim($apiKey) === '') {
            return ['status' => 'not_configured'];
        }
        if ($baseUrl === null) {
            return ['status' => 'unavailable'];
        }

        $timeoutSeconds = $query->remainingTimeoutSeconds(
            (int) config('services.subtitle_search.timeout_seconds', 5),
        );
        if ($timeoutSeconds === 0 || ! $this->rateLimiter->wait($this->code(), $query->deadlineAt)) {
            return ['status' => 'unavailable'];
        }

        $searchQuery = $this->searchQuery($query->title, $query->imdbId);

        return [
            'url' => $baseUrl.'/movies/search',
            'query' => $searchQuery,
            'headers' => ['X-API-Key' => trim($apiKey)],
            'timeout' => $timeoutSeconds,
        ];
    }

    public function candidatesFromResponse(
        SubtitleSearchQuery $query,
        Response|Throwable $response,
    ): array {
        if ($response instanceof Throwable) {
            Log::notice('SubSource subtitle search request failed.', [
                'exception' => $response::class,
                'season' => $query->seasonNumber,
                'episode' => $query->episodeNumber,
            ]);

            return ['status' => 'unavailable', 'results' => []];
        }

        if (! $response->successful()) {
            Log::notice('SubSource subtitle search returned a non-success response.', [
                'http_status' => $response->status(),
                'season' => $query->seasonNumber,
                'episode' => $query->episodeNumber,
            ]);

            return ['status' => 'unavailable', 'results' => []];
        }

        $payload = $response->json();
        if (! is_array($payload) || ($payload['success'] ?? null) !== true
            || ! is_array($payload['data'] ?? null)) {
            Log::notice('SubSource subtitle search returned an invalid response payload.', [
                'season' => $query->seasonNumber,
                'episode' => $query->episodeNumber,
            ]);

            return ['status' => 'unavailable', 'results' => []];
        }

        $baseUrl = $this->apiBaseUrl();
        if ($baseUrl !== null) {
            $cacheKey = 'subsource:response:'.hash(
                'sha256',
                $baseUrl.'/movies/search?'.http_build_query($this->searchQuery($query->title, $query->imdbId)),
            );
            try {
                Cache::put($cacheKey, $payload, now()->addHours(self::CACHE_HOURS));
            } catch (Throwable $exception) {
                Log::notice('SubSource subtitle search response could not be cached.', [
                    'exception' => $exception::class,
                ]);
            }
        }

        return $this->searchCandidates(
            $query->title,
            $query->year,
            $query->imdbId,
            $query->seasonNumber,
            $query->episodeNumber,
            $query->languageCode,
            $query->releaseName,
            $query->deadlineAt,
        );
    }

    /**
     * @return array{
     *     status: 'available'|'no_match'|'not_configured'|'unavailable',
     *     results: list<array<string, mixed>>,
     *     partial?: bool
     * }
     */
    public function searchCandidates(
        string $title,
        ?int $year,
        ?string $imdbId,
        ?int $seasonNumber,
        ?int $episodeNumber,
        ?string $languageCode,
        ?string $videoReleaseName = null,
        ?float $deadlineAt = null,
    ): array {
        $title = trim($title);
        if ($title === '' || (($seasonNumber === null) !== ($episodeNumber === null))
            || ($seasonNumber !== null && ($seasonNumber < 0 || $episodeNumber < 1))) {
            return ['status' => 'no_match', 'results' => []];
        }

        $apiKey = config('services.subsource.api_key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            return ['status' => 'not_configured', 'results' => []];
        }

        $languageName = $languageCode === null ? null : $this->languageName($languageCode);
        $baseUrl = $this->apiBaseUrl();
        if (($languageCode !== null && $languageName === null) || $baseUrl === null) {
            return ['status' => 'unavailable', 'results' => []];
        }

        $timeoutSeconds = $this->remainingTimeoutSeconds(
            $deadlineAt,
            max(1, (int) config('services.subtitle_search.timeout_seconds', 5)),
        );
        if ($timeoutSeconds === null) {
            return ['status' => 'unavailable', 'results' => []];
        }

        $searchPayload = $this->searchPayload($baseUrl, $title, $imdbId, false, $timeoutSeconds, 1, $deadlineAt);
        if ($searchPayload === null) {
            return ['status' => 'unavailable', 'results' => []];
        }

        $mediaResults = $this->matchingMediaResults(
            $searchPayload['data'],
            $title,
            $year,
            $imdbId,
            $seasonNumber,
        );
        if ($mediaResults === [] && $this->validImdbId($imdbId)) {
            $textSearchPayload = $this->cachedPayload(
                $baseUrl,
                '/movies/search',
                ['searchType' => 'text', 'q' => $this->searchTitle($title)],
                false,
                $timeoutSeconds,
                1,
                $deadlineAt,
            );
            if ($textSearchPayload === null) {
                return ['status' => 'unavailable', 'results' => []];
            }

            $mediaResults = $this->matchingMediaResults(
                $textSearchPayload['data'],
                $title,
                $year,
                $imdbId,
                $seasonNumber,
            );
        }

        $mediaResults = array_slice($mediaResults, 0, 3);
        $results = [];
        $partial = false;
        foreach ($mediaResults as $mediaResult) {
            $movieId = filter_var($mediaResult['movieId'] ?? null, FILTER_VALIDATE_INT);
            if (! is_int($movieId) || $movieId < 1) {
                continue;
            }

            $payload = $this->cachedPayload(
                $baseUrl,
                '/subtitles',
                [
                    'movieId' => $movieId,
                    ...($languageName === null ? [] : ['language' => $languageName]),
                    'hearingImpaired' => false,
                    'page' => 1,
                ],
                false,
                $timeoutSeconds,
                1,
                $deadlineAt,
            );
            if ($payload === null) {
                $partial = true;

                continue;
            }

            $pagination = is_array($payload['pagination'] ?? null) ? $payload['pagination'] : [];
            $reportedPages = filter_var($pagination['pages'] ?? 1, FILTER_VALIDATE_INT);
            $pageCount = min(
                self::MAX_INTERACTIVE_PAGES,
                max(1, is_int($reportedPages) ? $reportedPages : 1),
            );

            for ($page = 2; $page <= $pageCount; $page++) {
                $pageTimeout = $this->remainingTimeoutSeconds(
                    $deadlineAt,
                    max(1, (int) config('services.subtitle_search.timeout_seconds', 5)),
                );
                if ($pageTimeout === null) {
                    $partial = true;

                    break;
                }

                $pagePayload = $this->cachedPayload(
                    $baseUrl,
                    '/subtitles',
                    [
                        'movieId' => $movieId,
                        ...($languageName === null ? [] : ['language' => $languageName]),
                        'hearingImpaired' => false,
                        'page' => $page,
                    ],
                    false,
                    $pageTimeout,
                    1,
                    $deadlineAt,
                );
                if ($pagePayload === null) {
                    $partial = true;

                    break;
                }

                $payload['data'] = [...$payload['data'], ...$pagePayload['data']];
            }

            $candidates = array_values(array_filter(
                $payload['data'],
                fn (mixed $candidate): bool => is_array($candidate)
                    && $this->isLanguageCandidate($candidate, $movieId, $languageCode)
                    && ($seasonNumber === null || $this->candidateMatchesEpisode(
                        $this->releaseNames($candidate),
                        $seasonNumber,
                        $episodeNumber,
                    ))
                    && (! $this->releaseMatcher->hasFeatures($videoReleaseName)
                        || $this->matchesSelectedRelease($videoReleaseName, $this->releaseNames($candidate))),
            ));
            usort(
                $candidates,
                fn (array $left, array $right): int => $this->candidateScore($right, $videoReleaseName)
                    <=> $this->candidateScore($left, $videoReleaseName),
            );

            foreach (array_slice($candidates, 0, 20 - count($results)) as $candidate) {
                $subtitleId = filter_var($candidate['subtitleId'] ?? null, FILTER_VALIDATE_INT);
                if (! is_int($subtitleId) || $subtitleId < 1) {
                    continue;
                }

                $releaseNames = $this->releaseNames($candidate);
                $releaseName = $releaseNames[0] ?? '';
                $candidateLanguage = $this->languageCodeForName($candidate['language'] ?? null);
                if ($candidateLanguage === null) {
                    continue;
                }
                $filename = $candidate['fileName'] ?? $candidate['filename'] ?? null;

                $results[] = [
                    'provider' => 'SubSource',
                    'subtitle_id' => $subtitleId,
                    'movie_id' => $movieId,
                    'base_url' => $baseUrl,
                    'language' => $candidateLanguage,
                    'language_label' => ucfirst((string) $this->languageName($candidateLanguage)),
                    'release_name' => mb_substr($releaseName, 0, 180),
                    'filename' => is_string($filename) && trim($filename) !== ''
                        ? basename(trim($filename))
                        : ($releaseName !== '' ? mb_substr($releaseName, 0, 180) : 'Subtitle file'),
                    'identity_match' => $this->validImdbId($imdbId),
                    'episode_match' => true,
                    'release_compatible' => $this->releaseMatcher->hasFeatures($videoReleaseName)
                        ? $this->matchesSelectedRelease($videoReleaseName, $releaseNames)
                        : null,
                    'format_valid' => is_string($filename)
                        && in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['srt', 'vtt'], true),
                    'translation_type' => $this->translationType($candidate),
                ];
            }

            if (count($results) >= 20) {
                break;
            }
        }

        return [
            'status' => $results !== []
                ? 'available'
                : ($partial ? 'unavailable' : 'no_match'),
            'results' => $results,
            'partial' => $partial,
        ];
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array{contents: string, extension: 'srt'|'vtt'}|null
     */
    public function downloadCandidate(array $candidate, ?int $seasonNumber, ?int $episodeNumber): ?array
    {
        $subtitleId = filter_var($candidate['subtitle_id'] ?? null, FILTER_VALIDATE_INT);
        $baseUrl = $this->apiBaseUrl();
        if (! is_int($subtitleId) || $subtitleId < 1
            || ! is_string($candidate['base_url'] ?? null)
            || $baseUrl === null
            || $candidate['base_url'] !== $baseUrl) {
            return null;
        }

        $download = $this->downloadPayload($baseUrl, $subtitleId, false);
        if ($download === null) {
            return null;
        }

        $subtitle = $this->subtitleFromDownload(
            $download['contents'],
            $download['filename'],
            $seasonNumber,
            $episodeNumber,
            is_string($candidate['release_name'] ?? null) ? $candidate['release_name'] : null,
            is_string($candidate['language'] ?? null) ? $candidate['language'] : null,
            strtolower((string) ($candidate['language'] ?? '')) === 'ar',
        );

        if (! is_array($subtitle) || ! is_string($subtitle['contents'] ?? null)
            || ! is_string($subtitle['extension'] ?? null)) {
            $this->invalidateDownloadCache($subtitleId);

            return null;
        }

        return [
            'contents' => $subtitle['contents'],
            'extension' => $subtitle['extension'],
        ];
    }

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
        $title = trim($title);
        if ($title === '' || (($seasonNumber === null) !== ($episodeNumber === null))
            || ($seasonNumber !== null && ($seasonNumber < 0 || $episodeNumber < 1))) {
            Log::notice('SubSource subtitle search received incomplete title or episode details.', [
                'season' => $seasonNumber,
                'episode' => $episodeNumber,
            ]);

            return ['path' => null, 'status' => 'no_match'];
        }

        foreach (['srt', 'vtt'] as $extension) {
            $existingPath = $targetPath.'.ar.'.$extension;
            if (! $refreshCache && Storage::disk('local')->exists($existingPath)) {
                return ['path' => $existingPath, 'status' => 'attached'];
            }
        }

        $apiKey = config('services.subsource.api_key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            return ['path' => null, 'status' => 'not_configured'];
        }

        $baseUrl = $this->apiBaseUrl();
        if ($baseUrl === null) {
            Log::notice('SubSource subtitle API base URL is invalid.');

            return ['path' => null, 'status' => 'unavailable'];
        }

        $searchPayload = $this->searchPayload($baseUrl, $title, $imdbId, $refreshCache);
        if ($searchPayload === null) {
            return ['path' => null, 'status' => 'unavailable'];
        }

        $mediaResults = $this->matchingMediaResults(
            $searchPayload['data'],
            $title,
            $year,
            $imdbId,
            $seasonNumber,
        );

        if ($mediaResults === [] && $this->validImdbId($imdbId)) {
            $textSearchPayload = $this->cachedPayload(
                $baseUrl,
                '/movies/search',
                ['searchType' => 'text', 'q' => $this->searchTitle($title)],
                $refreshCache,
            );
            if ($textSearchPayload === null) {
                return ['path' => null, 'status' => 'unavailable'];
            }

            $mediaResults = $this->matchingMediaResults(
                $textSearchPayload['data'],
                $title,
                $year,
                $imdbId,
                $seasonNumber,
            );
        }

        if ($mediaResults === []) {
            return ['path' => null, 'status' => 'no_match'];
        }

        $hadDownloadFailure = false;
        $searchWasTruncated = false;
        $downloadAttempts = 0;

        foreach ($mediaResults as $mediaResult) {
            $movieId = filter_var($mediaResult['movieId'] ?? null, FILTER_VALIDATE_INT);
            if (! is_int($movieId) || $movieId < 1) {
                continue;
            }

            $pageCount = 1;
            for ($page = 1; $page <= $pageCount; $page++) {
                $payload = $this->cachedPayload(
                    $baseUrl,
                    '/subtitles',
                    [
                        'movieId' => $movieId,
                        'language' => 'arabic',
                        'hearingImpaired' => false,
                        'page' => $page,
                    ],
                    $refreshCache,
                );
                if ($payload === null) {
                    return ['path' => null, 'status' => 'unavailable'];
                }

                $pagination = is_array($payload['pagination'] ?? null) ? $payload['pagination'] : [];
                $reportedPages = filter_var($pagination['pages'] ?? 1, FILTER_VALIDATE_INT);
                $pageCount = max(1, is_int($reportedPages) ? $reportedPages : 1);
                if ($pageCount > self::MAX_SUBTITLE_PAGES) {
                    $searchWasTruncated = true;
                    $pageCount = self::MAX_SUBTITLE_PAGES;
                }

                $candidates = array_values(array_filter(
                    $payload['data'],
                    fn (mixed $candidate): bool => is_array($candidate)
                        && $this->isArabicCandidate($candidate, $movieId)
                        && $this->matchesSelectedRelease($releaseName, $this->releaseNames($candidate)),
                ));
                usort(
                    $candidates,
                    fn (array $left, array $right): int => $this->candidateScore(
                        $right,
                        $releaseName,
                    ) <=> $this->candidateScore($left, $releaseName),
                );

                foreach ($candidates as $candidate) {
                    if ($this->releaseConflicts($releaseName, $this->releaseNames($candidate))) {
                        continue;
                    }

                    $subtitleId = filter_var($candidate['subtitleId'] ?? null, FILTER_VALIDATE_INT);
                    if (! is_int($subtitleId) || $subtitleId < 1) {
                        continue;
                    }

                    if ($downloadAttempts >= self::MAX_DOWNLOAD_ATTEMPTS) {
                        $searchWasTruncated = true;

                        break 3;
                    }
                    $downloadAttempts++;

                    $download = $this->downloadPayload($baseUrl, $subtitleId, $refreshCache);
                    if ($download === null) {
                        $hadDownloadFailure = true;

                        continue;
                    }

                    $subtitle = $this->subtitleFromDownload(
                        $download['contents'],
                        $download['filename'],
                        $seasonNumber,
                        $episodeNumber,
                        $releaseName,
                    );
                    if ($subtitle === null) {
                        $this->invalidateDownloadCache($subtitleId);
                        $hadDownloadFailure = true;

                        continue;
                    }
                    if ($subtitle === []) {
                        $this->invalidateDownloadCache($subtitleId);

                        continue;
                    }

                    $path = $targetPath.'.ar.'.$subtitle['extension'];
                    try {
                        $saved = Storage::disk('local')->put($path, $subtitle['contents']);
                    } catch (Throwable $exception) {
                        Log::warning('SubSource subtitle could not be saved to private storage.', [
                            'exception' => $exception::class,
                            'season' => $seasonNumber,
                            'episode' => $episodeNumber,
                        ]);

                        return ['path' => null, 'status' => 'unavailable'];
                    }

                    if (! $saved) {
                        Log::warning('SubSource subtitle could not be saved to private storage.', [
                            'season' => $seasonNumber,
                            'episode' => $episodeNumber,
                        ]);

                        return ['path' => null, 'status' => 'unavailable'];
                    }

                    return [
                        'path' => $path,
                        'status' => 'attached',
                        'metadata' => $this->subtitleMetadata($candidate, $releaseName),
                    ];
                }
            }
        }

        return [
            'path' => null,
            'status' => $hadDownloadFailure || $searchWasTruncated ? 'unavailable' : 'no_match',
        ];
    }

    private function apiBaseUrl(): ?string
    {
        $baseUrl = config('services.subsource.base_url');
        if (! is_string($baseUrl)) {
            return null;
        }

        $baseUrl = rtrim(trim($baseUrl), '/');
        $parts = parse_url($baseUrl);

        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === 'api.subsource.net'
            && (! isset($parts['port']) || (int) $parts['port'] === 443)
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ($parts['path'] ?? '') === '/api/v1'
            && ! isset($parts['query'])
            && ! isset($parts['fragment'])
                ? $baseUrl
                : null;
    }

    /**
     * @return array{success: true, data: array<mixed>}|null
     */
    private function searchPayload(
        string $baseUrl,
        string $title,
        ?string $imdbId,
        bool $refreshCache,
        int $timeoutSeconds = 20,
        int $maxAttempts = self::MAX_API_ATTEMPTS,
        ?float $deadlineAt = null,
    ): ?array {
        return $this->cachedPayload(
            $baseUrl,
            '/movies/search',
            $this->searchQuery($title, $imdbId),
            $refreshCache,
            $timeoutSeconds,
            $maxAttempts,
            $deadlineAt,
        );
    }

    /** @return array{searchType: 'imdb', imdb: string}|array{searchType: 'text', q: string} */
    private function searchQuery(string $title, ?string $imdbId): array
    {
        return $this->validImdbId($imdbId)
            ? ['searchType' => 'imdb', 'imdb' => $imdbId]
            : ['searchType' => 'text', 'q' => $this->searchTitle($title)];
    }

    /**
     * @param  array<mixed>  $results
     * @return list<array<string, mixed>>
     */
    private function matchingMediaResults(
        array $results,
        string $title,
        ?int $year,
        ?string $imdbId,
        ?int $seasonNumber,
    ): array {
        $normalizedTitle = $this->normalizeTitle($title);
        $isSeries = $seasonNumber !== null;

        $matches = array_values(array_filter($results, function (mixed $result) use (
            $normalizedTitle,
            $year,
            $imdbId,
            $seasonNumber,
            $isSeries,
        ): bool {
            if (! is_array($result)) {
                return false;
            }

            $resultTitle = is_string($result['title'] ?? null) ? $result['title'] : '';
            $alternateTitle = is_string($result['alternateTitle'] ?? null) ? $result['alternateTitle'] : '';
            if ($normalizedTitle !== $this->normalizeTitle($resultTitle)
                && $normalizedTitle !== $this->normalizeTitle($alternateTitle)) {
                return false;
            }

            if ($this->validImdbId($imdbId) && ($result['imdbId'] ?? null) !== $imdbId) {
                return false;
            }

            if ($year !== null && (! is_numeric($result['releaseYear'] ?? null)
                || (int) $result['releaseYear'] !== $year)) {
                return false;
            }

            $type = mb_strtolower(trim((string) ($result['type'] ?? '')));
            if ($isSeries) {
                $resultSeason = filter_var($result['season'] ?? null, FILTER_VALIDATE_INT);

                return in_array($type, ['series', 'tvseries', 'tv series', 'tv-series'], true)
                    && $resultSeason === $seasonNumber;
            }

            return $type === 'movie' && ($result['season'] ?? null) === null;
        }));

        usort(
            $matches,
            static fn (array $left, array $right): int => (int) ($right['subtitleCount'] ?? 0)
                <=> (int) ($left['subtitleCount'] ?? 0),
        );

        return $matches;
    }

    /**
     * @param  array<string, int|string|bool>  $query
     * @return array{success: true, data: array<mixed>}|null
     */
    private function cachedPayload(
        string $baseUrl,
        string $path,
        array $query,
        bool $refreshCache,
        int $timeoutSeconds = 20,
        int $maxAttempts = self::MAX_API_ATTEMPTS,
        ?float $deadlineAt = null,
    ): ?array {
        $url = $baseUrl.$path;
        $cacheKey = 'subsource:response:'.hash('sha256', $url.'?'.http_build_query($query));

        if (! $refreshCache) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (Throwable $exception) {
                Log::notice('SubSource subtitle API response cache could not be read.', [
                    'exception' => $exception::class,
                ]);
            }
        }

        try {
            $requestTimeout = $this->remainingTimeoutSeconds($deadlineAt, $timeoutSeconds);
            if ($requestTimeout === null) {
                return null;
            }

            $response = $this->throttledGet($url, $query, $requestTimeout, $maxAttempts, $deadlineAt);
        } catch (Throwable $exception) {
            Log::notice('SubSource subtitle API request could not be completed.', [
                'exception' => $exception::class,
                'endpoint' => $path,
            ]);

            return null;
        }

        if (! $response->successful()) {
            Log::notice('SubSource subtitle API returned a non-success response.', [
                'http_status' => $response->status(),
                'endpoint' => $path,
            ]);

            return null;
        }

        $payload = $response->json();
        if (! is_array($payload) || ($payload['success'] ?? null) !== true
            || ! is_array($payload['data'] ?? null)) {
            Log::notice('SubSource subtitle API returned an invalid response payload.', [
                'endpoint' => $path,
            ]);

            return null;
        }

        try {
            Cache::put($cacheKey, $payload, now()->addHours(self::CACHE_HOURS));
        } catch (Throwable $exception) {
            Log::notice('SubSource subtitle API response could not be cached.', [
                'exception' => $exception::class,
                'endpoint' => $path,
            ]);
        }

        return $payload;
    }

    private function throttledGet(
        string $url,
        array $query,
        int $timeoutSeconds = 20,
        int $maxAttempts = self::MAX_API_ATTEMPTS,
        ?float $deadlineAt = null,
    ): Response {
        $apiKey = trim((string) config('services.subsource.api_key'));
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                if ($deadlineAt === null) {
                    $response = Cache::lock('subsource:request-interval', 30)
                        ->block(30, function () use ($url, $query, $apiKey, $timeoutSeconds): Response {
                            $lastRequestAt = Cache::get('subsource:last-request-at');
                            if (is_numeric($lastRequestAt)) {
                                $delay = 1 - (microtime(true) - (float) $lastRequestAt);
                                if ($delay > 0) {
                                    usleep((int) ceil($delay * 1_000_000));
                                }
                            }

                            Cache::put('subsource:last-request-at', microtime(true), now()->addMinutes(2));

                            return Http::withHeaders(['X-API-Key' => $apiKey])
                                ->connectTimeout(5)
                                ->timeout($timeoutSeconds)
                                ->withoutRedirecting()
                                ->get($url, $query);
                        });
                } else {
                    if (! $this->rateLimiter->wait($this->code(), $deadlineAt)) {
                        throw new ConnectionException('Subtitle search deadline exceeded.');
                    }

                    $response = Http::withHeaders(['X-API-Key' => $apiKey])
                        ->connectTimeout(5)
                        ->timeout($timeoutSeconds)
                        ->withoutRedirecting()
                        ->get($url, $query);
                }
            } catch (ConnectionException $exception) {
                if ($attempt >= $maxAttempts) {
                    throw $exception;
                }

                continue;
            }

            if (
                $attempt >= $maxAttempts
                || (! $response->serverError() && $response->status() !== 429)
            ) {
                return $response;
            }
        }
    }

    private function downloadPayload(string $baseUrl, int $subtitleId, bool $refreshCache): ?array
    {
        $cacheKey = 'subsource:download:'.$subtitleId;
        if (! $refreshCache) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached) && is_string($cached['contents'] ?? null)) {
                    return $cached;
                }
            } catch (Throwable $exception) {
                Log::notice('SubSource subtitle download cache could not be read.', [
                    'exception' => $exception::class,
                    'subtitle_id' => $subtitleId,
                ]);
            }
        }

        try {
            $response = $this->throttledGet($baseUrl.'/subtitles/'.$subtitleId.'/download', []);
        } catch (Throwable $exception) {
            Log::notice('SubSource subtitle download request could not be completed.', [
                'exception' => $exception::class,
                'subtitle_id' => $subtitleId,
            ]);

            return null;
        }

        $contents = $response->body();
        if (! $response->successful() || $contents === '' || strlen($contents) > self::MAX_DOWNLOAD_BYTES
            || (! str_starts_with($contents, 'PK')
                && $this->subtitleExtension($this->filenameFromHeader($response), $contents) === null)) {
            Log::notice('SubSource subtitle download returned an invalid response.', [
                'http_status' => $response->status(),
                'content_length' => strlen($contents),
                'subtitle_id' => $subtitleId,
            ]);

            return null;
        }

        $download = [
            'contents' => $contents,
            'filename' => $this->filenameFromHeader($response),
        ];

        try {
            Cache::put($cacheKey, $download, now()->addHours(self::CACHE_HOURS));
        } catch (Throwable $exception) {
            Log::notice('SubSource subtitle download could not be cached.', [
                'exception' => $exception::class,
                'subtitle_id' => $subtitleId,
            ]);
        }

        return $download;
    }

    private function invalidateDownloadCache(int $subtitleId): void
    {
        try {
            Cache::forget('subsource:download:'.$subtitleId);
        } catch (Throwable $exception) {
            Log::notice('Invalid SubSource subtitle cache entry could not be removed.', [
                'exception' => $exception::class,
                'subtitle_id' => $subtitleId,
            ]);
        }
    }

    private function remainingTimeoutSeconds(?float $deadlineAt, int $maximum): ?int
    {
        if ($deadlineAt === null) {
            return max(1, $maximum);
        }

        $remaining = (int) ceil($deadlineAt - microtime(true));

        return $remaining > 0 ? min(max(1, $maximum), $remaining) : null;
    }

    private function filenameFromHeader(Response $response): string
    {
        $disposition = (string) $response->header('Content-Disposition');
        if (preg_match('/filename="?([^";]+)"?/i', $disposition, $matches) !== 1) {
            return 'subtitle';
        }

        return basename(str_replace('\\', '/', trim($matches[1])));
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function isArabicCandidate(array $candidate, int $movieId): bool
    {
        $language = mb_strtolower(trim((string) ($candidate['language'] ?? '')));
        if (! in_array($language, ['arabic', 'ar', 'ara'], true)
            || (string) ($candidate['movieId'] ?? '') !== (string) $movieId
            || $this->isTrue($candidate['hearingImpaired'] ?? false)) {
            return false;
        }

        return filter_var($candidate['subtitleId'] ?? null, FILTER_VALIDATE_INT) !== false;
    }

    /** @param array<string, mixed> $candidate */
    private function isLanguageCandidate(array $candidate, int $movieId, ?string $languageCode): bool
    {
        $candidateLanguage = $this->languageCodeForName($candidate['language'] ?? null);

        return (string) ($candidate['movieId'] ?? '') === (string) $movieId
            && $candidateLanguage !== null
            && ($languageCode === null || $candidateLanguage === strtolower($languageCode))
            && ! $this->isTrue($candidate['hearingImpaired'] ?? false)
            && filter_var($candidate['subtitleId'] ?? null, FILTER_VALIDATE_INT) !== false;
    }

    private function languageCodeForName(mixed $language): ?string
    {
        if (! is_string($language)) {
            return null;
        }

        $language = mb_strtolower(trim($language));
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
            'chi' => 'zh',
            'zho' => 'zh',
        ];
        $language = $aliases[$language] ?? $language;
        if (array_key_exists($language, self::LANGUAGE_NAMES)) {
            return $language;
        }

        $code = array_search($language, self::LANGUAGE_NAMES, true);

        return is_string($code) ? $code : null;
    }

    private function languageName(string $languageCode): ?string
    {
        return self::LANGUAGE_NAMES[strtolower($languageCode)] ?? null;
    }

    private const LANGUAGE_NAMES = [
        'ar' => 'arabic',
        'en' => 'english',
        'fr' => 'french',
        'de' => 'german',
        'es' => 'spanish',
        'it' => 'italian',
        'pt' => 'portuguese',
        'ru' => 'russian',
        'tr' => 'turkish',
        'hi' => 'hindi',
        'ja' => 'japanese',
        'ko' => 'korean',
        'zh' => 'chinese',
        'nl' => 'dutch',
        'sv' => 'swedish',
        'pl' => 'polish',
        'he' => 'hebrew',
        'el' => 'greek',
        'id' => 'indonesian',
        'th' => 'thai',
        'uk' => 'ukrainian',
        'fa' => 'persian',
        'ro' => 'romanian',
        'cs' => 'czech',
        'hu' => 'hungarian',
        'da' => 'danish',
        'fi' => 'finnish',
        'no' => 'norwegian',
        'sr' => 'serbian',
        'hr' => 'croatian',
        'bn' => 'bengali',
        'ur' => 'urdu',
        'vi' => 'vietnamese',
        'ms' => 'malay',
    ];

    /**
     * @param  list<string>  $candidateReleases
     */
    private function candidateMatchesEpisode(array $candidateReleases, int $seasonNumber, ?int $episodeNumber): bool
    {
        if ($episodeNumber === null || $candidateReleases === []) {
            return false;
        }

        $patterns = [
            '/(?<![A-Z0-9])S0*(\d{1,2})[ ._-]*E0*(\d{1,3})(?!\d)/i',
            '/(?<!\d)0*(\d{1,2})\s*[xX]\s*0*(\d{1,3})(?!\d)/',
            '/season\D{0,4}0*(\d{1,2})\D+episode\D{0,4}0*(\d{1,3})(?!\d)/i',
        ];

        foreach ($candidateReleases as $release) {
            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, $release, $matches, PREG_SET_ORDER) === false) {
                    continue;
                }

                foreach ($matches as $match) {
                    if ((int) $match[1] === $seasonNumber && (int) $match[2] === $episodeNumber) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @param array<string, mixed> $candidate */
    private function translationType(array $candidate): ?string
    {
        if ($this->isTrue($candidate['machineTranslated'] ?? false)
            || $this->isTrue($candidate['machine_translated'] ?? false)) {
            return 'machine_translated';
        }

        $description = mb_strtolower(implode(' ', array_filter([
            $candidate['translationType'] ?? null,
            $candidate['translation_type'] ?? null,
            $candidate['translatedFrom'] ?? null,
            $candidate['translated_from'] ?? null,
        ], 'is_string')));

        return str_contains($description, 'machine') || str_contains($description, 'translated from')
            ? 'machine_translated'
            : null;
    }

    private function isTrue(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function candidateScore(array $candidate, ?string $releaseName): int
    {
        $releaseScore = 0;
        foreach ($this->releaseNames($candidate) as $candidateRelease) {
            $releaseScore = max($releaseScore, $this->releaseMatchScore($candidateRelease, $releaseName));
        }

        return ($releaseScore * 1_000_000)
            + ((int) ($candidate['downloads'] ?? 0) * 100)
            + ((int) ($candidate['rating'] ?? 0));
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return list<string>
     */
    private function releaseNames(array $candidate): array
    {
        $releaseInfo = $candidate['releaseInfo'] ?? [];
        if (is_string($releaseInfo) && trim($releaseInfo) !== '') {
            return [trim($releaseInfo)];
        }

        if (! is_array($releaseInfo)) {
            return [];
        }

        return array_values(array_filter(
            $releaseInfo,
            static fn (mixed $release): bool => is_string($release) && trim($release) !== '',
        ));
    }

    /**
     * @param  list<string>  $candidateReleases
     */
    private function matchesSelectedRelease(?string $releaseName, array $candidateReleases): bool
    {
        if ($releaseName === null || trim($releaseName) === '') {
            return false;
        }

        foreach ($candidateReleases as $candidateRelease) {
            if ($this->releaseMatcher->matches($releaseName, $candidateRelease)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $candidateReleases
     */
    private function releaseConflicts(?string $releaseName, array $candidateReleases): bool
    {
        if ($releaseName === null || trim($releaseName) === '' || $candidateReleases === []) {
            return false;
        }

        foreach ($candidateReleases as $candidateRelease) {
            if (! $this->releaseMatcher->conflicts($releaseName, $candidateRelease)) {
                return false;
            }
        }

        return true;
    }

    private function releaseMatchScore(string $candidate, ?string $releaseName): int
    {
        if ($releaseName === null || trim($releaseName) === '') {
            return 0;
        }

        $requestedTokens = preg_split(
            '/[^\pL\pN]+/u',
            mb_strtolower($releaseName),
            -1,
            PREG_SPLIT_NO_EMPTY,
        ) ?: [];
        $candidateTokens = preg_split(
            '/[^\pL\pN]+/u',
            mb_strtolower($candidate),
            -1,
            PREG_SPLIT_NO_EMPTY,
        ) ?: [];

        return count(array_intersect(array_unique($requestedTokens), array_unique($candidateTokens)));
    }

    /**
     * @return array{contents: string, extension: 'srt'|'vtt', filename: string}|array{}|null
     */
    private function subtitleFromDownload(
        string $contents,
        string $filename,
        ?int $seasonNumber,
        ?int $episodeNumber,
        ?string $releaseName,
        ?string $languageCode = 'ar',
        bool $requireArabic = true,
    ): ?array {
        if (str_starts_with($contents, 'PK')) {
            $entries = $this->archiveEntries(
                $contents,
                $seasonNumber,
                $episodeNumber,
                $releaseName,
            );
            if ($entries === null) {
                return null;
            }
        } else {
            $entries = [['filename' => $filename, 'contents' => $contents]];
        }

        $matches = [];
        foreach ($entries as $entry) {
            $extension = $this->subtitleExtension($entry['filename'], $entry['contents']);
            if ($extension === null
                || ($seasonNumber !== null && ! $this->fileMatchesEpisode(
                    $entry['filename'],
                    $seasonNumber,
                    $episodeNumber,
                ))
                || $this->releaseMatcher->conflicts($releaseName, $entry['filename'])) {
                continue;
            }

            $utf8 = SubtitleText::toUtf8($entry['contents'], $languageCode);
            if ($utf8 === null || ($requireArabic && ! SubtitleText::containsArabic($utf8))
                || ! $this->containsSubtitleCues($utf8, $extension)) {
                continue;
            }

            $matches[] = [
                'contents' => $utf8,
                'extension' => $extension,
                'filename' => $entry['filename'],
            ];
        }

        usort($matches, function (array $left, array $right) use ($releaseName): int {
            $extensionScore = (int) ($right['extension'] === 'srt') <=> (int) ($left['extension'] === 'srt');
            if ($extensionScore !== 0) {
                return $extensionScore;
            }

            return $this->releaseMatchScore($right['filename'], $releaseName)
                <=> $this->releaseMatchScore($left['filename'], $releaseName);
        });

        return $matches[0] ?? [];
    }

    /**
     * @return list<array{filename: string, contents: string}>|null
     */
    private function archiveEntries(
        string $contents,
        ?int $seasonNumber,
        ?int $episodeNumber,
        ?string $releaseName,
    ): ?array {
        if (! class_exists(ZipArchive::class)) {
            Log::warning('SubSource returned a subtitle archive but the PHP ZIP extension is unavailable.');

            return null;
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'subsource-');
        if ($temporaryPath === false) {
            Log::warning('A temporary SubSource archive could not be created.');

            return null;
        }

        try {
            if (file_put_contents($temporaryPath, $contents, LOCK_EX) === false) {
                Log::warning('A temporary SubSource archive could not be written.');

                return null;
            }

            $archive = new ZipArchive;
            if ($archive->open($temporaryPath) !== true) {
                Log::notice('SubSource returned an unreadable subtitle archive.');

                return null;
            }

            try {
                if ($archive->numFiles > self::MAX_ARCHIVE_ENTRIES) {
                    Log::notice('SubSource subtitle archive contains too many entries.', [
                        'entries' => $archive->numFiles,
                    ]);

                    return null;
                }

                $entries = [];
                $totalExtractedBytes = 0;
                for ($index = 0; $index < $archive->numFiles; $index++) {
                    $archiveName = $archive->getNameIndex($index);
                    if (! is_string($archiveName)) {
                        continue;
                    }

                    $filename = basename(str_replace('\\', '/', $archiveName));
                    if (! in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['srt', 'vtt'], true)) {
                        continue;
                    }
                    if (($seasonNumber !== null && ! $this->fileMatchesEpisode(
                        $filename,
                        $seasonNumber,
                        $episodeNumber,
                    )) || $this->releaseMatcher->conflicts($releaseName, $filename)) {
                        continue;
                    }

                    $stat = $archive->statIndex($index);
                    if (! is_array($stat)) {
                        continue;
                    }

                    $entrySize = (int) ($stat['size'] ?? 0);
                    if ($entrySize < 0 || $entrySize > self::MAX_DOWNLOAD_BYTES
                        || $totalExtractedBytes + $entrySize > self::MAX_TOTAL_EXTRACTED_BYTES) {
                        Log::notice('SubSource subtitle archive entry exceeds the extraction size limit.', [
                            'filename' => $filename,
                        ]);

                        return null;
                    }

                    $stream = $archive->getStream($archiveName);
                    if (! is_resource($stream)) {
                        continue;
                    }

                    try {
                        $subtitleContents = stream_get_contents(
                            $stream,
                            min(self::MAX_DOWNLOAD_BYTES, self::MAX_TOTAL_EXTRACTED_BYTES - $totalExtractedBytes) + 1,
                        );
                    } finally {
                        fclose($stream);
                    }

                    if (! is_string($subtitleContents)
                        || strlen($subtitleContents) > self::MAX_DOWNLOAD_BYTES
                        || $totalExtractedBytes + strlen($subtitleContents) > self::MAX_TOTAL_EXTRACTED_BYTES) {
                        Log::notice('SubSource subtitle archive entry exceeded its extraction size limit.', [
                            'filename' => $filename,
                        ]);

                        return null;
                    }

                    if (is_string($subtitleContents)) {
                        $entries[] = ['filename' => $filename, 'contents' => $subtitleContents];
                        $totalExtractedBytes += strlen($subtitleContents);
                    }
                }

                return $entries;
            } finally {
                $archive->close();
            }
        } finally {
            if (is_file($temporaryPath) && ! unlink($temporaryPath)) {
                Log::warning('A temporary SubSource archive could not be removed.', [
                    'temporary_path' => $temporaryPath,
                ]);
            }
        }
    }

    private function fileMatchesEpisode(string $filename, int $seasonNumber, ?int $episodeNumber): bool
    {
        if ($episodeNumber === null) {
            return false;
        }

        $patterns = [
            '/\bS(?<season>\d{1,2})[ ._-]*E(?<episode>\d{1,3})\b/i',
            '/\b(?<season>\d{1,2})x(?<episode>\d{1,3})\b/i',
            '/\bS(?<season>\d{1,2})\b.*?\bEpisode[ ._-]*(?<episode>\d{1,3})\b/i',
            '/\bSeason[ ._-]*(?<season>\d{1,2})\b.*?\bEpisode[ ._-]*(?<episode>\d{1,3})\b/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $filename, $match) === 1) {
                return (int) $match['season'] === $seasonNumber
                    && (int) $match['episode'] === $episodeNumber;
            }
        }

        return false;
    }

    private function subtitleExtension(string $filename, string $contents): ?string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (in_array($extension, ['srt', 'vtt'], true)) {
            return $extension;
        }

        if (str_starts_with(ltrim($contents, "\xEF\xBB\xBF \t\n\r"), 'WEBVTT')) {
            return 'vtt';
        }

        return preg_match('/\d{2}:\d{2}:\d{2}[,.]\d{3}\s+-->/m', $contents) === 1 ? 'srt' : null;
    }

    private function containsSubtitleCues(string $contents, string $extension): bool
    {
        return $extension === 'vtt'
            ? str_starts_with(ltrim($contents, "\xEF\xBB\xBF \t\n\r"), 'WEBVTT')
                && preg_match('/\d{2}:\d{2}\.\d{3}\s+-->/m', $contents) === 1
            : preg_match('/\d{2}:\d{2}:\d{2}[,.]\d{3}\s+-->/m', $contents) === 1;
    }

    private function subtitleMetadata(array $candidate, ?string $releaseName): array
    {
        $metadata = ['provider' => 'SubSource'];
        $releases = $this->releaseNames($candidate);
        usort(
            $releases,
            fn (string $left, string $right): int => $this->releaseMatchScore($right, $releaseName)
                <=> $this->releaseMatchScore($left, $releaseName),
        );
        if (is_string($releases[0] ?? null) && trim($releases[0]) !== '') {
            $metadata['release'] = trim($releases[0]);
        }

        $contributors = $candidate['contributors'] ?? [];
        if (is_array($contributors)) {
            foreach ($contributors as $contributor) {
                if (is_array($contributor) && is_string($contributor['displayname'] ?? null)
                    && trim($contributor['displayname']) !== '') {
                    $metadata['uploader'] = trim($contributor['displayname']);

                    break;
                }
            }
        }
        if (! isset($metadata['uploader']) && is_numeric($candidate['uploaderId'] ?? null)) {
            $metadata['uploader'] = (string) $candidate['uploaderId'];
        }

        return $metadata;
    }

    private function searchTitle(string $title): string
    {
        return trim(preg_replace('/\s*\((?:19|20)\d{2}\)\s*$/', '', $title) ?? $title);
    }

    private function normalizeTitle(string $title): string
    {
        $title = mb_strtolower($this->searchTitle($title));
        $normalized = preg_replace('/[^\pL\pN]+/u', ' ', $title);

        return trim(is_string($normalized) ? $normalized : $title);
    }

    private function validImdbId(?string $imdbId): bool
    {
        return is_string($imdbId) && preg_match('/^tt\d+$/', $imdbId) === 1;
    }
}
