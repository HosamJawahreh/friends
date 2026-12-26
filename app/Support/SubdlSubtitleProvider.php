<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SubdlSubtitleProvider implements SubtitleProvider, SubtitleSearchProvider
{
    private const API_URL = 'https://api.subdl.com/api/v1/subtitles';

    private const MAX_SUBTITLE_BYTES = 25_000_000;

    public function __construct(
        private SubtitleReleaseMatcher $releaseMatcher,
        private SubtitleProviderRateLimiter $rateLimiter,
    ) {}

    public function code(): string
    {
        return 'subdl';
    }

    public function name(): string
    {
        return 'SubDL';
    }

    public function prepareSearch(SubtitleSearchQuery $query): array
    {
        if (! config('services.subtitle_search.providers.subdl.enabled', true)) {
            return ['status' => 'disabled'];
        }

        $apiKey = config('services.subdl.api_key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            return ['status' => 'not_configured'];
        }

        $timeoutSeconds = $query->remainingTimeoutSeconds(
            (int) config('services.subtitle_search.timeout_seconds', 5),
        );
        if ($timeoutSeconds === 0 || ! $this->rateLimiter->wait($this->code(), $query->deadlineAt)) {
            return ['status' => 'unavailable'];
        }

        return [
            'url' => self::API_URL,
            'query' => [
                'api_key' => trim($apiKey),
                ...$this->searchParameters(
                    $query->title,
                    $query->year,
                    $query->imdbId,
                    $query->seasonNumber,
                    $query->episodeNumber,
                    $query->languageCode,
                ),
            ],
            'timeout' => $timeoutSeconds,
        ];
    }

    public function candidatesFromResponse(
        SubtitleSearchQuery $query,
        Response|Throwable $response,
    ): array {
        if ($response instanceof Throwable) {
            Log::notice('SubDL subtitle search request failed.', [
                'exception' => $response::class,
                'season' => $query->seasonNumber,
                'episode' => $query->episodeNumber,
            ]);

            return ['status' => 'unavailable', 'results' => []];
        }

        if (! $response->successful()) {
            Log::notice('SubDL subtitle search returned a non-success response.', [
                'http_status' => $response->status(),
                'season' => $query->seasonNumber,
                'episode' => $query->episodeNumber,
            ]);

            return ['status' => 'unavailable', 'results' => []];
        }

        $payload = $response->json();
        if (! is_array($payload) || ! is_array($payload['subtitles'] ?? null)) {
            Log::notice('SubDL subtitle search returned an invalid payload.', [
                'season' => $query->seasonNumber,
                'episode' => $query->episodeNumber,
            ]);

            return ['status' => 'unavailable', 'results' => []];
        }

        return $this->parseCandidates($payload['subtitles'], $query);
    }

    /**
     * @return array{
     *     status: 'available'|'no_match'|'not_configured'|'unavailable',
     *     results: list<array{language: string, language_label: string, release_name: string, uploader: ?string, filename: string, url: string}>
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
    ): array {
        $query = new SubtitleSearchQuery(
            $title,
            $year,
            $imdbId,
            null,
            $seasonNumber,
            $episodeNumber,
            $languageCode,
            $videoReleaseName,
        );
        $request = $this->prepareSearch($query);
        if (isset($request['status'])) {
            return ['status' => $request['status'], 'results' => []];
        }

        $timeoutSeconds = max(1, (int) ($request['timeout'] ?? 5));
        try {
            $response = $this->pendingRequest($timeoutSeconds)
                ->get($request['url'], $request['query'] ?? []);
        } catch (Throwable $exception) {
            Log::notice('Subtitle candidate search could not be completed.', [
                'exception' => $exception::class,
                'season' => $seasonNumber,
                'episode' => $episodeNumber,
            ]);

            return ['status' => 'unavailable', 'results' => []];
        }

        return $this->candidatesFromResponse($query, $response);
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array{contents: string, extension: 'srt'|'vtt'}|null
     */
    public function downloadCandidate(array $candidate, ?int $seasonNumber, ?int $episodeNumber): ?array
    {
        $url = is_string($candidate['url'] ?? null) ? $this->approvedDownloadUrl($candidate['url']) : null;
        $filename = is_string($candidate['filename'] ?? null) ? basename($candidate['filename']) : null;
        if ($url === null || $filename === null) {
            return null;
        }

        $download = $this->downloadFile($url);
        if ($download === null) {
            return null;
        }

        $contents = $download['contents'];
        $extension = $this->subtitleExtension($filename, $contents);
        if ($extension === null && str_starts_with($contents, "PK\x03\x04")) {
            $archiveEntry = $this->subtitleFromArchive($contents, $seasonNumber, $episodeNumber);
            if ($archiveEntry !== null) {
                $contents = $archiveEntry['contents'];
                $extension = $archiveEntry['extension'];
            }
        }
        if ($extension === null || ! in_array($extension, ['srt', 'vtt'], true)) {
            return null;
        }

        $contents = SubtitleText::toUtf8($contents, (string) ($candidate['language'] ?? ''));
        if ($contents === null || ! $this->containsSubtitleCues($contents, $extension)
            || (strtolower((string) ($candidate['language'] ?? '')) === 'ar'
                && ! SubtitleText::containsArabic($contents))) {
            return null;
        }

        return ['contents' => $contents, 'extension' => $extension];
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
    ): array {
        $apiKey = config('services.subdl.api_key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            return ['path' => null, 'status' => 'not_configured'];
        }

        try {
            $response = $this->pendingRequest(20)
                ->get(self::API_URL, [
                    'api_key' => trim($apiKey),
                    ...$this->searchParameters($title, $year, $imdbId, $seasonNumber, $episodeNumber),
                ]);
        } catch (Throwable $exception) {
            Log::notice('SubDL subtitle search could not be completed.', [
                'exception' => $exception::class,
                'season' => $seasonNumber,
                'episode' => $episodeNumber,
            ]);

            return ['path' => null, 'status' => 'unavailable'];
        }

        if (! $response->successful()) {
            Log::notice('SubDL subtitle search returned a non-success response.', [
                'http_status' => $response->status(),
                'season' => $seasonNumber,
                'episode' => $episodeNumber,
            ]);

            return ['path' => null, 'status' => 'unavailable'];
        }

        $payload = $response->json();
        if (! is_array($payload) || ! is_array($payload['subtitles'] ?? null)) {
            Log::notice('SubDL subtitle search returned an invalid payload.', [
                'season' => $seasonNumber,
                'episode' => $episodeNumber,
            ]);

            return ['path' => null, 'status' => 'unavailable'];
        }

        $subtitles = is_array($payload) && is_array($payload['subtitles'] ?? null)
            ? $payload['subtitles']
            : [];
        $candidates = array_values(array_filter(
            $subtitles,
            fn (mixed $candidate): bool => is_array($candidate)
                && $this->matchesRequest($candidate, $seasonNumber, $episodeNumber)
                && ($seasonNumber === null || $this->matchesSelectedRelease($candidate, $releaseName)),
        ));
        usort($candidates, function (array $left, array $right) use ($releaseName): int {
            $releaseMatch = $this->releaseMatchScore($right, $releaseName)
                <=> $this->releaseMatchScore($left, $releaseName);

            return $releaseMatch !== 0
                ? $releaseMatch
                : $this->candidateScore($right) <=> $this->candidateScore($left);
        });
        $candidates = array_slice($candidates, 0, 10);

        foreach ($candidates as $candidate) {
            foreach ($this->candidateFiles($candidate, $seasonNumber, $episodeNumber) as $file) {
                $download = $this->downloadFile($file['url']);
                if ($download === null) {
                    continue;
                }

                $contents = $download['contents'];
                $extension = $this->subtitleExtension($file['filename'], $contents);
                if ($extension === null && str_starts_with($contents, "PK\x03\x04")) {
                    $archiveEntry = $this->subtitleFromArchive($contents, $seasonNumber, $episodeNumber);
                    if ($archiveEntry !== null) {
                        $contents = $archiveEntry['contents'];
                        $extension = $archiveEntry['extension'];
                    }
                }
                if ($extension === null) {
                    continue;
                }

                $contents = SubtitleText::toUtf8($contents);
                if ($contents === null || ! SubtitleText::containsArabic($contents)
                    || ! $this->containsSubtitleCues($contents, $extension)) {
                    continue;
                }

                $path = $targetPath.'.ar.'.$extension;
                try {
                    $saved = Storage::disk('local')->put($path, $contents);
                } catch (Throwable $exception) {
                    Log::warning('SubDL subtitle could not be saved to private storage.', [
                        'exception' => $exception::class,
                        'season' => $seasonNumber,
                        'episode' => $episodeNumber,
                    ]);

                    return ['path' => null, 'status' => 'unavailable'];
                }

                if (! $saved) {
                    Log::warning('SubDL subtitle could not be saved to private storage.', [
                        'season' => $seasonNumber,
                        'episode' => $episodeNumber,
                    ]);

                    return ['path' => null, 'status' => 'unavailable'];
                }

                $metadata = ['provider' => 'SubDL'];
                if (is_string($candidate['release_name'] ?? null) && trim($candidate['release_name']) !== '') {
                    $metadata['release'] = trim($candidate['release_name']);
                }
                foreach (['uploader', 'author'] as $key) {
                    if (is_string($candidate[$key] ?? null) && trim($candidate[$key]) !== '') {
                        $metadata['uploader'] = trim($candidate[$key]);

                        break;
                    }
                }

                return ['path' => $path, 'status' => 'attached', 'metadata' => $metadata];
            }
        }

        return ['path' => null, 'status' => $candidates === [] ? 'no_match' : 'unavailable'];
    }

    /**
     * @param  list<mixed>  $subtitles
     * @return array{status: 'available'|'no_match', results: list<array<string, mixed>>}
     */
    private function parseCandidates(array $subtitles, SubtitleSearchQuery $query): array
    {
        $candidates = array_values(array_filter(
            $subtitles,
            fn (mixed $candidate): bool => is_array($candidate)
                && $this->identityMatch($candidate, $query) !== false
                && $this->candidateYearMatches($candidate, $query->year, $query->seasonNumber)
                && $this->matchesEpisode($candidate, $query->seasonNumber, $query->episodeNumber)
                && (! $this->releaseMatcher->hasFeatures($query->releaseName)
                    || $this->matchesSelectedRelease($candidate, $query->releaseName))
                && $this->languageDetails($candidate['language'] ?? null) !== null
                && ($query->languageCode === null
                    || $this->languageDetails($candidate['language'] ?? null)['code'] === strtolower($query->languageCode)),
        ));
        usort($candidates, fn (array $left, array $right): int => $this->candidateScore($right) <=> $this->candidateScore($left));

        $results = [];
        foreach (array_slice($candidates, 0, 20) as $candidate) {
            $language = $this->languageDetails($candidate['language'] ?? null);
            if ($language === null) {
                continue;
            }

            $releaseName = trim((string) ($candidate['release_name'] ?? ''));
            $uploader = null;
            foreach (['uploader', 'author'] as $key) {
                if (is_string($candidate[$key] ?? null) && trim($candidate[$key]) !== '') {
                    $uploader = mb_substr(trim($candidate[$key]), 0, 100);

                    break;
                }
            }

            foreach ($this->candidateFiles($candidate, $query->seasonNumber, $query->episodeNumber) as $file) {
                $extension = strtolower(pathinfo($file['filename'], PATHINFO_EXTENSION));
                if (! in_array($extension, ['srt', 'vtt'], true)) {
                    continue;
                }

                $results[] = [
                    'provider' => 'SubDL',
                    'language' => $language['code'],
                    'language_label' => $language['label'],
                    'release_name' => mb_substr($releaseName, 0, 180),
                    'uploader' => $uploader,
                    'filename' => $file['filename'],
                    'url' => $file['url'],
                    'identity_match' => $this->identityMatch($candidate, $query),
                    'episode_match' => $query->seasonNumber === null
                        || $this->matchesEpisode($candidate, $query->seasonNumber, $query->episodeNumber),
                    'release_compatible' => $this->releaseMatcher->hasFeatures($query->releaseName)
                        ? $this->matchesSelectedRelease($candidate, $query->releaseName)
                        : null,
                    'format_valid' => in_array($extension, ['srt', 'vtt'], true),
                    'translation_type' => $this->translationType($candidate),
                ];

                if (count($results) >= 40) {
                    break 2;
                }
            }
        }

        return [
            'status' => $results === [] ? 'no_match' : 'available',
            'results' => $results,
        ];
    }

    /** @param array<string, mixed> $candidate */
    private function candidateYearMatches(array $candidate, ?int $year, ?int $seasonNumber): bool
    {
        if ($year === null || $seasonNumber !== null) {
            return true;
        }

        foreach (['year', 'release_year'] as $key) {
            if (is_numeric($candidate[$key] ?? null)) {
                return (int) $candidate[$key] === $year;
            }
        }

        if (preg_match('/\b(?:19|20)\d{2}\b/', (string) ($candidate['release_name'] ?? ''), $matches) !== 1) {
            return true;
        }

        return (int) $matches[0] === $year;
    }

    /** @param array<string, mixed> $candidate */
    private function identityMatch(array $candidate, SubtitleSearchQuery $query): ?bool
    {
        foreach (['imdb_id', 'imdb'] as $key) {
            if (is_string($candidate[$key] ?? null) && is_string($query->imdbId)) {
                return strtolower(trim($candidate[$key])) === strtolower(trim($query->imdbId));
            }
        }

        foreach (['tmdb_id', 'tmdb'] as $key) {
            if (is_numeric($candidate[$key] ?? null) && $query->tmdbId !== null) {
                return (int) $candidate[$key] === $query->tmdbId;
            }
        }

        return is_string($query->imdbId) && preg_match('/^tt\d+$/', $query->imdbId) === 1
            ? true
            : null;
    }

    /** @param array<string, mixed> $candidate */
    private function translationType(array $candidate): ?string
    {
        foreach (['machine_translated', 'machineTranslated'] as $key) {
            if (($candidate[$key] ?? false) === true || ($candidate[$key] ?? null) === 1
                || ($candidate[$key] ?? null) === '1') {
                return 'machine_translated';
            }
        }

        $description = mb_strtolower(implode(' ', array_filter([
            $candidate['translation_type'] ?? null,
            $candidate['translationType'] ?? null,
            $candidate['translated_from'] ?? null,
            $candidate['translatedFrom'] ?? null,
        ], 'is_string')));

        return str_contains($description, 'machine') || str_contains($description, 'translated from')
            ? 'machine_translated'
            : null;
    }

    /** @return array<string, int|string> */
    private function searchParameters(
        string $title,
        ?int $year,
        ?string $imdbId,
        ?int $seasonNumber,
        ?int $episodeNumber,
        ?string $languageCode = 'AR',
    ): array {
        $searchTitle = trim(preg_replace('/\s*\((?:19|20)\d{2}\)\s*$/', '', $title) ?? $title);
        $parameters = [
            'film_name' => $searchTitle,
            'type' => $seasonNumber === null ? 'movie' : 'tv',
            'subs_per_page' => 30,
            'unpack' => 1,
        ];

        if ($languageCode !== null) {
            $parameters['languages'] = strtoupper($languageCode);
        }

        if ($year !== null) {
            $parameters['year'] = $year;
        }
        if ($imdbId !== null && preg_match('/^tt\d+$/', $imdbId) === 1) {
            $parameters['imdb_id'] = $imdbId;
        }
        if ($seasonNumber !== null && $episodeNumber !== null) {
            $parameters['season_number'] = $seasonNumber;
            $parameters['episode_number'] = $episodeNumber;
        }

        return $parameters;
    }

    /** @param array<string, mixed> $candidate */
    private function matchesRequest(array $candidate, ?int $seasonNumber, ?int $episodeNumber): bool
    {
        $language = $this->languageDetails($candidate['language'] ?? null);

        return $language !== null
            && $language['code'] === 'ar'
            && ! ($candidate['hi'] ?? false)
            && $this->matchesEpisode($candidate, $seasonNumber, $episodeNumber);
    }

    /** @param array<string, mixed> $candidate */
    private function matchesEpisode(array $candidate, ?int $seasonNumber, ?int $episodeNumber): bool
    {
        if ($seasonNumber === null) {
            return ! isset($candidate['season']) && ! isset($candidate['episode']);
        }

        $candidateSeason = filter_var($candidate['season'] ?? $candidate['season_number'] ?? null, FILTER_VALIDATE_INT);
        $candidateEpisode = filter_var($candidate['episode'] ?? $candidate['episode_number'] ?? null, FILTER_VALIDATE_INT);
        if (($candidateSeason === false || $candidateSeason === null || $candidateEpisode === false || $candidateEpisode === null)
            && preg_match('/\bS(?<season>\d{1,2})E(?<episode>\d{1,3})\b/i', (string) ($candidate['release_name'] ?? ''), $match) === 1) {
            $candidateSeason = (int) $match['season'];
            $candidateEpisode = (int) $match['episode'];
        }

        return $candidateSeason === $seasonNumber && $candidateEpisode === $episodeNumber;
    }

    /**
     * @return array{code: string, label: string}|null
     */
    private function languageDetails(mixed $language): ?array
    {
        if (! is_string($language) || trim($language) === '') {
            return null;
        }

        $normalized = mb_strtolower(trim($language));
        $languages = [
            'ar' => ['arabic', 'ara'],
            'en' => ['english', 'eng'],
            'fr' => ['french', 'fra', 'fre'],
            'de' => ['german', 'deu', 'ger'],
            'es' => ['spanish', 'spa'],
            'it' => ['italian', 'ita'],
            'pt' => ['portuguese', 'por'],
            'ru' => ['russian', 'rus'],
            'tr' => ['turkish', 'tur'],
            'hi' => ['hindi', 'hin'],
            'ja' => ['japanese', 'jpn'],
            'ko' => ['korean', 'kor'],
            'zh' => ['chinese', 'zho', 'chi'],
            'nl' => ['dutch', 'nld', 'dut'],
            'sv' => ['swedish', 'swe'],
            'pl' => ['polish', 'pol'],
            'he' => ['hebrew', 'heb'],
            'el' => ['greek', 'ell', 'gre'],
            'id' => ['indonesian', 'ind'],
            'th' => ['thai', 'tha'],
            'uk' => ['ukrainian', 'ukr'],
            'fa' => ['persian', 'fas', 'per'],
            'ro' => ['romanian', 'ron', 'rum'],
            'cs' => ['czech', 'ces', 'cze'],
            'hu' => ['hungarian', 'hun'],
            'da' => ['danish', 'dan'],
            'fi' => ['finnish', 'fin'],
            'no' => ['norwegian', 'nor'],
            'sr' => ['serbian', 'srp'],
            'hr' => ['croatian', 'hrv'],
            'bn' => ['bengali', 'ben'],
            'ur' => ['urdu', 'urd'],
            'vi' => ['vietnamese', 'vie'],
            'ms' => ['malay', 'msa', 'may'],
        ];

        foreach ($languages as $code => $aliases) {
            $matchesAlias = false;

            foreach ($aliases as $alias) {
                if (str_starts_with($normalized, $alias.' ') || str_starts_with($normalized, $alias.'-')) {
                    $matchesAlias = true;
                    break;
                }
            }

            if ($normalized === $code || in_array($normalized, $aliases, true) || $matchesAlias) {
                return ['code' => $code, 'label' => ucfirst($aliases[0])];
            }
        }

        if (preg_match('/^[a-z]{2,3}$/', $normalized) === 1) {
            return ['code' => $normalized, 'label' => strtoupper($normalized)];
        }

        return null;
    }

    /** @param array<string, mixed> $candidate */
    private function candidateScore(array $candidate): int
    {
        $candidateRelease = mb_strtolower((string) ($candidate['release_name'] ?? ''));

        return (int) ($candidate['num_downloads'] ?? 0)
            + ((int) ($candidate['rating'] ?? 0) * 100)
            + (str_contains($candidateRelease, '720p') ? 20 : 0)
            + (str_contains($candidateRelease, 'bluray') ? 10 : 0);
    }

    /** @param array<string, mixed> $candidate */
    private function matchesSelectedRelease(array $candidate, ?string $releaseName): bool
    {
        if ($releaseName === null || trim($releaseName) === '') {
            return false;
        }

        $candidateRelease = $candidate['release_name'] ?? null;

        return is_string($candidateRelease)
            && $this->releaseMatcher->matches($releaseName, $candidateRelease);
    }

    /** @param array<string, mixed> $candidate */
    private function releaseMatchScore(array $candidate, ?string $releaseName): int
    {
        $sourceTokens = array_unique(preg_split('/[^a-z0-9]+/i', mb_strtolower((string) $releaseName), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $candidateTokens = array_unique(preg_split('/[^a-z0-9]+/i', mb_strtolower((string) ($candidate['release_name'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return count(array_intersect($sourceTokens, $candidateTokens));
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return list<array{url: string, filename: string}>
     */
    private function candidateFiles(array $candidate, ?int $seasonNumber, ?int $episodeNumber): array
    {
        $files = $candidate['files'] ?? $candidate['unpack_files'] ?? [];
        $matched = [];

        if (is_array($files)) {
            if (! array_is_list($files)) {
                $files = [$files];
            }
            $singleFile = count($files) === 1;
            foreach ($files as $file) {
                if (! is_array($file)) {
                    continue;
                }

                $filename = $this->fileName($file);
                $url = $this->fileUrl($file);
                if ($filename === null || $url === null
                    || (! $singleFile && ! $this->fileMatchesEpisode($filename, $seasonNumber, $episodeNumber))) {
                    continue;
                }

                $matched[] = ['url' => $url, 'filename' => $filename];
            }
        }

        if ($matched === []) {
            $url = is_string($candidate['url'] ?? null) ? $this->approvedDownloadUrl($candidate['url']) : null;
            $filename = is_string($candidate['file_name'] ?? null)
                ? $candidate['file_name']
                : ($url !== null ? basename((string) parse_url($url, PHP_URL_PATH)) : 'subtitle');
            if ($url !== null) {
                $matched[] = ['url' => $url, 'filename' => $filename];
            }
        }

        usort($matched, static fn (array $left, array $right): int => (int) (strtolower(pathinfo($left['filename'], PATHINFO_EXTENSION)) === 'srt')
            <=> (int) (strtolower(pathinfo($right['filename'], PATHINFO_EXTENSION)) === 'srt'));

        return array_slice(array_reverse($matched), 0, 5);
    }

    /** @param array<string, mixed> $file */
    private function fileName(array $file): ?string
    {
        foreach (['file_name', 'filename', 'name'] as $key) {
            if (is_string($file[$key] ?? null) && trim($file[$key]) !== '') {
                return basename(trim($file[$key]));
            }
        }

        return null;
    }

    /** @param array<string, mixed> $file */
    private function fileUrl(array $file): ?string
    {
        foreach (['url', 'file_url', 'link'] as $key) {
            if (is_string($file[$key] ?? null)) {
                return $this->approvedDownloadUrl($file[$key]);
            }
        }

        return null;
    }

    private function approvedDownloadUrl(string $url): ?string
    {
        if (str_starts_with($url, '/')) {
            $url = 'https://dl.subdl.com'.$url;
        }

        $parsed = parse_url($url);

        return is_array($parsed)
            && strtolower((string) ($parsed['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parsed['host'] ?? '')) === 'dl.subdl.com'
            && ! isset($parsed['user']) && ! isset($parsed['pass'])
            && (! isset($parsed['port']) || (int) $parsed['port'] === 443)
                ? $url
                : null;
    }

    private function fileMatchesEpisode(string $filename, ?int $seasonNumber, ?int $episodeNumber): bool
    {
        if ($seasonNumber === null || $episodeNumber === null) {
            return true;
        }

        if (preg_match('/\bS(?<season>\d{1,2})E(?<episode>\d{1,3})\b/i', $filename, $match) === 1) {
            return (int) $match['season'] === $seasonNumber && (int) $match['episode'] === $episodeNumber;
        }

        return false;
    }

    /** @return array{contents: string}|null */
    private function downloadFile(string $url): ?array
    {
        try {
            $response = $this->pendingRequest(30)
                ->get($url);
        } catch (Throwable $exception) {
            Log::notice('SubDL subtitle file download failed.', ['exception' => $exception::class]);

            return null;
        }

        if (! $response->successful() || strlen($response->body()) > self::MAX_SUBTITLE_BYTES) {
            Log::notice('SubDL subtitle file returned an invalid response.', [
                'http_status' => $response->status(),
                'content_length' => strlen($response->body()),
            ]);

            return null;
        }

        return ['contents' => $response->body()];
    }

    private function pendingRequest(int $timeoutSeconds): PendingRequest
    {
        return Http::connectTimeout(5)
            ->timeout($timeoutSeconds)
            ->retry(
                [1000, 2000],
                0,
                static fn (Throwable $exception): bool => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException
                        && ($exception->response->serverError() || $exception->response->status() === 429)),
                false,
            )
            ->withoutRedirecting();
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

    /** @return array{contents: string, extension: 'srt'|'vtt'}|null */
    private function subtitleFromArchive(string $contents, ?int $seasonNumber, ?int $episodeNumber): ?array
    {
        if (! class_exists(\ZipArchive::class)) {
            Log::warning('SubDL returned a ZIP archive but the PHP ZIP extension is unavailable.');

            return null;
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'subdl-');
        if ($temporaryPath === false) {
            return null;
        }

        try {
            if (file_put_contents($temporaryPath, $contents, LOCK_EX) === false) {
                return null;
            }

            $archive = new \ZipArchive;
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

                    $entries[] = ['index' => $index, 'filename' => $filename];
                }

                $matchingEntries = array_values(array_filter(
                    $entries,
                    fn (array $entry): bool => $this->fileMatchesEpisode($entry['filename'], $seasonNumber, $episodeNumber),
                ));
                $selected = count($matchingEntries) === 1
                    ? $matchingEntries[0]
                    : (count($matchingEntries) === 0 && count($entries) === 1 ? $entries[0] : null);
                if ($selected === null) {
                    return null;
                }

                $stat = $archive->statIndex($selected['index']);
                if (! is_array($stat) || (int) ($stat['size'] ?? 0) > self::MAX_SUBTITLE_BYTES) {
                    return null;
                }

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
                Log::warning('A temporary SubDL archive could not be removed.', ['temporary_path' => $temporaryPath]);
            }
        }
    }
}
