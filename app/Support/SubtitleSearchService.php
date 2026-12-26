<?php

namespace App\Support;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\SubtitleTrack;
use App\Models\User;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class SubtitleSearchService
{
    private const LANGUAGES = SubtitleLanguage::LANGUAGE_NAMES;

    public function __construct(
        private SubsourceSubtitleProvider $subsourceProvider,
        private SubdlSubtitleProvider $subdlProvider,
        private SubtitlecatSubtitleProvider $subtitlecatProvider,
        private MediaSubtitleInspector $subtitleInspector,
        private PrivateMediaLibrary $mediaLibrary,
    ) {}

    /** @return array<string, string> */
    public function languageOptions(): array
    {
        return self::LANGUAGES;
    }

    /**
     * @return array{
     *     status: 'available'|'no_match'|'not_configured'|'unavailable',
     *     search_id: string|null,
     *     partial: bool,
     *     results: list<array{index: int, language: string, language_code: string, label: string, filename: string, provider: string, release_name: string, uploader: ?string, translation_type: ?string}>
     * }
     */
    public function searchMovie(User $user, Movie $movie, ?string $language): array
    {
        $metadata = $movie->source_metadata ?? [];
        $year = is_numeric($metadata['year'] ?? null) ? (int) $metadata['year'] : null;
        $imdbId = $metadata['imdb_id'] ?? $metadata['imdb'] ?? null;
        $tmdbId = is_numeric($metadata['tmdb_id'] ?? null) && (int) $metadata['tmdb_id'] > 0
            ? (int) $metadata['tmdb_id']
            : null;
        $releaseName = trim($movie->filename);

        return $this->search(
            $user,
            'movie',
            (int) $movie->getKey(),
            $movie->title,
            $year,
            is_string($imdbId) ? $imdbId : null,
            $tmdbId,
            null,
            null,
            $language,
            $releaseName === '' ? null : $releaseName,
        );
    }

    /**
     * @return array{
     *     status: 'available'|'no_match'|'not_configured'|'unavailable',
     *     search_id: string|null,
     *     partial: bool,
     *     results: list<array{index: int, language: string, language_code: string, label: string, filename: string, provider: string, release_name: string, uploader: ?string, translation_type: ?string}>
     * }
     */
    public function searchEpisode(User $user, Episode $episode, ?string $language): array
    {
        $episode->loadMissing('series');
        $series = $episode->series;
        abort_unless($series !== null, 404);
        $metadata = $series->imports()->latest('id')->first(['source_metadata'])?->source_metadata ?? [];
        $year = is_numeric($metadata['year'] ?? null) ? (int) $metadata['year'] : null;
        $imdbId = $metadata['imdb_id'] ?? $metadata['imdb'] ?? null;
        $tmdbId = is_numeric($metadata['tmdb_id'] ?? null) && (int) $metadata['tmdb_id'] > 0
            ? (int) $metadata['tmdb_id']
            : null;
        $releaseName = trim($episode->filename);

        return $this->search(
            $user,
            'episode',
            (int) $episode->getKey(),
            $series->title,
            $year,
            is_string($imdbId) ? $imdbId : null,
            $tmdbId,
            $episode->season_number,
            $episode->episode_number,
            $language,
            $releaseName === '' ? null : $releaseName,
        );
    }

    public function selectMovie(User $user, Movie $movie, string $searchId, int $candidateIndex): SubtitleTrack
    {
        return $this->select($user, 'movie', $movie, $searchId, $candidateIndex, null, null);
    }

    public function selectEpisode(User $user, Episode $episode, string $searchId, int $candidateIndex): SubtitleTrack
    {
        return $this->select(
            $user,
            'episode',
            $episode,
            $searchId,
            $candidateIndex,
            $episode->season_number,
            $episode->episode_number,
        );
    }

    /**
     * @return array{
     *     status: 'available'|'no_match'|'not_configured'|'unavailable',
     *     search_id: string|null,
     *     partial: bool,
     *     results: list<array{index: int, language: string, language_code: string, label: string, filename: string, provider: string, release_name: string, uploader: ?string, translation_type: ?string}>
     * }
     */
    private function search(
        User $user,
        string $mediaType,
        int $mediaId,
        string $title,
        ?int $year,
        ?string $imdbId,
        ?int $tmdbId,
        ?int $seasonNumber,
        ?int $episodeNumber,
        ?string $language,
        ?string $releaseName,
    ): array {
        $languageCode = $language === null || $language === 'all' ? null : strtolower($language);
        $timeoutSeconds = max(1, (int) config('services.subtitle_search.global_timeout_seconds', 10));
        $query = new SubtitleSearchQuery(
            $title,
            $year,
            $imdbId,
            $tmdbId,
            $seasonNumber,
            $episodeNumber,
            $languageCode,
            $releaseName,
            microtime(true) + $timeoutSeconds,
        );
        $providers = $this->searchProviders();
        $providerResults = $this->searchProvidersConcurrently($query, $providers);

        $candidates = [];
        foreach ($providerResults as $providerResult) {
            array_push($candidates, ...$providerResult['results']);
        }
        $candidates = $this->deduplicateCandidates($candidates, $languageCode);
        usort(
            $candidates,
            fn (array $left, array $right): int => $this->candidateScore($right, $languageCode)
                <=> $this->candidateScore($left, $languageCode),
        );
        $candidates = array_slice($candidates, 0, 40);

        if ($candidates === []) {
            $statuses = array_column($providerResults, 'status');
            $status = in_array('unavailable', $statuses, true)
                ? 'unavailable'
                : (in_array('not_configured', $statuses, true) ? 'not_configured' : 'no_match');

            return [
                'status' => $status,
                'search_id' => null,
                'partial' => false,
                'results' => [],
            ];
        }

        $searchId = (string) Str::uuid();
        Cache::put(
            $this->cacheKey($user, $mediaType, $mediaId, $searchId),
            $candidates,
            now()->addMinutes(15),
        );

        $results = [];
        foreach ($candidates as $index => $candidate) {
            $languageCode = strtolower(trim($candidate['language']));
            $languageName = self::LANGUAGES[$languageCode];
            $releaseName = trim($candidate['release_name']);
            $results[] = [
                'index' => $index,
                'language' => $languageName,
                'language_code' => $languageCode,
                'label' => $releaseName === ''
                    ? $languageName.' subtitles'
                    : $languageName.' · '.$releaseName,
                'filename' => $candidate['filename'],
                'provider' => (string) ($candidate['provider'] ?? 'Subtitle provider'),
                'translation_type' => $candidate['translation_type'] ?? null,
                'release_name' => $releaseName,
                'uploader' => is_string($candidate['uploader'] ?? null)
                    ? $candidate['uploader']
                    : null,
            ];
        }

        $partialSearch = false;
        foreach ($providerResults as $providerResult) {
            if (($providerResult['partial'] ?? false)
                || in_array($providerResult['status'], ['unavailable', 'not_configured'], true)) {
                $partialSearch = true;
                break;
            }
        }

        return [
            'status' => 'available',
            'search_id' => $searchId,
            'partial' => $partialSearch,
            'results' => $results,
        ];
    }

    /** @return list<SubtitleSearchProvider> */
    private function searchProviders(): array
    {
        return [
            $this->subsourceProvider,
            $this->subdlProvider,
            $this->subtitlecatProvider,
        ];
    }

    /**
     * @param  list<SubtitleSearchProvider>  $providers
     * @return list<array{status: string, results: list<array<string, mixed>>, partial?: bool}>
     */
    private function searchProvidersConcurrently(SubtitleSearchQuery $query, array $providers): array
    {
        $results = [];
        $pendingProviders = [];
        foreach ($providers as $provider) {
            $code = $provider->code();
            if (! config("services.subtitle_search.providers.{$code}.enabled", true)) {
                continue;
            }

            $cacheKey = 'subtitle-search:provider:v1:'.$code.':'.$query->cacheKey();
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached) && is_string($cached['status'] ?? null)
                    && is_array($cached['results'] ?? null)) {
                    $results[$code] = $cached;

                    continue;
                }
            } catch (Throwable $exception) {
                Log::notice('Subtitle provider result cache could not be read.', [
                    'provider' => $code,
                    'exception' => $exception::class,
                ]);
            }

            try {
                $request = $provider->prepareSearch($query);
            } catch (Throwable $exception) {
                Log::notice('Subtitle provider request could not be prepared.', [
                    'provider' => $code,
                    'exception' => $exception::class,
                ]);
                $results[$code] = ['status' => 'unavailable', 'results' => []];

                continue;
            }

            if (isset($request['status'])) {
                if ($request['status'] !== 'disabled') {
                    $results[$code] = ['status' => $request['status'], 'results' => []];
                }

                continue;
            }

            if (! is_string($request['url'] ?? null) || ! str_starts_with($request['url'], 'https://')) {
                Log::notice('Subtitle provider returned an invalid search request.', ['provider' => $code]);
                $results[$code] = ['status' => 'unavailable', 'results' => []];

                continue;
            }

            $pendingProviders[$code] = ['provider' => $provider, 'request' => $request];
        }

        if ($pendingProviders !== []) {
            $timeoutSeconds = $query->remainingTimeoutSeconds(
                max(1, (int) config('services.subtitle_search.timeout_seconds', 5)),
            );
            if ($timeoutSeconds === 0) {
                foreach ($pendingProviders as $code => $_) {
                    $results[$code] = ['status' => 'unavailable', 'results' => []];
                }
            } else {
                try {
                    $responses = Http::pool(function (Pool $pool) use ($pendingProviders, $timeoutSeconds): array {
                        $requests = [];
                        foreach ($pendingProviders as $code => $entry) {
                            $specification = $entry['request'];
                            $providerTimeout = min(
                                $timeoutSeconds,
                                max(1, (int) ($specification['timeout'] ?? $timeoutSeconds)),
                            );
                            $pending = $pool->as($code)
                                ->connectTimeout(min(3, $providerTimeout))
                                ->timeout($providerTimeout)
                                ->withoutRedirecting();
                            if (is_array($specification['headers'] ?? null)) {
                                $pending = $pending->withHeaders($specification['headers']);
                            }

                            $requests[] = $pending->get(
                                $specification['url'],
                                is_array($specification['query'] ?? null) ? $specification['query'] : [],
                            );
                        }

                        return $requests;
                    }, concurrency: max(1, min(
                        count($pendingProviders),
                        (int) config('services.subtitle_search.max_concurrency', 3),
                    )));
                } catch (Throwable $exception) {
                    Log::notice('Concurrent subtitle provider searches failed.', [
                        'exception' => $exception::class,
                        'provider_count' => count($pendingProviders),
                    ]);
                    $responses = [];
                }

                foreach ($pendingProviders as $code => $entry) {
                    $response = $responses[$code] ?? new \RuntimeException('The provider search returned no response.');
                    try {
                        $providerResult = $entry['provider']->candidatesFromResponse($query, $response);
                    } catch (Throwable $exception) {
                        Log::notice('Subtitle provider response could not be processed.', [
                            'provider' => $code,
                            'exception' => $exception::class,
                        ]);
                        $providerResult = ['status' => 'unavailable', 'results' => []];
                    }

                    if (! is_string($providerResult['status'] ?? null)
                        || ! is_array($providerResult['results'] ?? null)) {
                        Log::notice('Subtitle provider returned an invalid candidate result.', ['provider' => $code]);
                        $providerResult = ['status' => 'unavailable', 'results' => []];
                    }

                    $results[$code] = $providerResult;
                    if (in_array($providerResult['status'], ['available', 'no_match'], true)) {
                        try {
                            Cache::put(
                                'subtitle-search:provider:v1:'.$code.':'.$query->cacheKey(),
                                $providerResult,
                                now()->addMinutes(max(
                                    1,
                                    (int) config('services.subtitle_search.result_cache_minutes', 10),
                                )),
                            );
                        } catch (Throwable $exception) {
                            Log::notice('Subtitle provider result could not be cached.', [
                                'provider' => $code,
                                'exception' => $exception::class,
                            ]);
                        }
                    }
                }
            }
        }

        return array_values($results);
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return list<array<string, mixed>>
     */
    private function deduplicateCandidates(array $candidates, ?string $languageCode): array
    {
        $unique = [];
        foreach ($candidates as $candidate) {
            $language = is_string($candidate['language'] ?? null)
                ? strtolower(trim($candidate['language']))
                : '';
            if (! array_key_exists($language, self::LANGUAGES)
                || ($languageCode !== null && $language !== $languageCode)) {
                continue;
            }

            $contentHash = $candidate['sha256'] ?? $candidate['content_hash'] ?? null;
            $release = $this->normalizeCandidateText($candidate['release_name'] ?? null);
            $filename = $this->normalizeCandidateText($candidate['filename'] ?? null);
            $url = is_string($candidate['url'] ?? null) ? $candidate['url'] : '';
            $fallback = $release === '' && $filename === ''
                ? basename((string) parse_url($url, PHP_URL_PATH))
                : '';
            $identity = is_string($contentHash) && $contentHash !== ''
                ? 'hash:'.strtolower($contentHash)
                : 'metadata:'.hash('sha256', json_encode(
                    [$language, $release, $filename !== '' ? $filename : $fallback],
                    JSON_THROW_ON_ERROR,
                ));

            if (! isset($unique[$identity])) {
                $unique[$identity] = $candidate;

                continue;
            }

            $existing = $unique[$identity];
            $translationTypes = [
                $existing['translation_type'] ?? null,
                $candidate['translation_type'] ?? null,
            ];
            $winner = $this->candidateScore($candidate, $languageCode)
                > $this->candidateScore($existing, $languageCode)
                    ? $candidate
                    : $existing;
            if (in_array('machine_translated', $translationTypes, true)) {
                $winner['translation_type'] = 'machine_translated';
            }
            $unique[$identity] = $winner;
        }

        return array_values($unique);
    }

    /** @param array<string, mixed> $candidate
     * @return array{int, int, int, int, int, int, int}
     */
    private function candidateScore(array $candidate, ?string $languageCode): array
    {
        $translationType = $candidate['translation_type'] ?? null;
        $translationScore = in_array($translationType, ['human', 'native'], true)
            ? 2
            : ($translationType === 'machine_translated' ? 0 : 1);
        $providerScore = match ($candidate['provider'] ?? null) {
            'SubSource' => 3,
            'SubDL' => 2,
            'SubtitleCat' => 1,
            default => 0,
        };

        return [
            ($candidate['identity_match'] ?? false) === true ? 1 : 0,
            ($candidate['episode_match'] ?? false) === true ? 1 : 0,
            ($candidate['release_compatible'] ?? false) === true ? 1 : 0,
            $languageCode !== null && ($candidate['language'] ?? null) === $languageCode ? 1 : 0,
            ($candidate['format_valid'] ?? false) === true ? 1 : 0,
            $translationScore,
            $providerScore,
        ];
    }

    private function normalizeCandidateText(mixed $value): string
    {
        return is_string($value)
            ? Str::of(Str::ascii(mb_strtolower(trim($value))))->replaceMatches('/[^a-z0-9]+/', ' ')->trim()->toString()
            : '';
    }

    private function select(
        User $user,
        string $mediaType,
        Movie|Episode $media,
        string $searchId,
        int $candidateIndex,
        ?int $seasonNumber,
        ?int $episodeNumber,
    ): SubtitleTrack {
        $candidates = Cache::get($this->cacheKey($user, $mediaType, (int) $media->getKey(), $searchId));
        abort_unless(is_array($candidates) && is_array($candidates[$candidateIndex] ?? null), 404);

        $candidate = $candidates[$candidateIndex];
        $languageCode = is_string($candidate['language'] ?? null)
            ? strtolower(trim($candidate['language']))
            : '';
        abort_unless(array_key_exists($languageCode, self::LANGUAGES), 404);

        $inspection = $this->subtitleInspector->inspect($media);
        if ($inspection['burned_in_language'] === $languageCode) {
            throw ValidationException::withMessages([
                'candidate' => 'The '.self::LANGUAGES[$languageCode].' subtitle is burned into the video image and cannot be safely overlaid again.',
            ]);
        }

        $existingLanguageTrack = $media->subtitleTracks()
            ->whereRaw('LOWER(language) = ?', [$languageCode])
            ->where('validation_status', 'validated')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
        if ($existingLanguageTrack instanceof SubtitleTrack) {
            return $existingLanguageTrack;
        }

        $providerName = (string) ($candidate['provider'] ?? '');
        $sourceIdentifier = match ($providerName) {
            'SubDL' => $candidate['url'] ?? '',
            'SubSource' => $candidate['subtitle_id'] ?? '',
            'SubtitleCat' => $candidate['url'] ?? '',
            default => '',
        };
        abort_unless($sourceIdentifier !== '', 404);
        $sourceKey = hash('sha256', $mediaType.':'.$media->getKey().':'.$providerName.':'.$sourceIdentifier);
        $existingTrack = $media->subtitleTracks()
            ->where('source_key', $sourceKey)
            ->where('validation_status', 'validated')
            ->first();
        if ($existingTrack instanceof SubtitleTrack) {
            return $existingTrack;
        }

        $provider = match ($providerName) {
            'SubDL' => $this->subdlProvider,
            'SubSource' => $this->subsourceProvider,
            'SubtitleCat' => $this->subtitlecatProvider,
            default => abort(404),
        };
        $subtitle = $provider->downloadCandidate($candidate, $seasonNumber, $episodeNumber);
        if ($subtitle === null) {
            throw ValidationException::withMessages([
                'candidate' => 'The selected subtitle could not be downloaded or validated. Search again and choose another result.',
            ]);
        }

        $contentHash = hash('sha256', $subtitle['contents']);
        $legacyPath = $this->legacySubtitlePath($media, $languageCode);
        if ($legacyPath !== null) {
            $legacyHash = hash_file('sha256', $legacyPath);
            if (is_string($legacyHash) && hash_equals($legacyHash, $contentHash)) {
                throw ValidationException::withMessages([
                    'candidate' => 'This subtitle is already available with the selected language.',
                ]);
            }

            if ($legacyHash === false) {
                Log::notice('An associated subtitle file could not be fingerprinted for duplicate detection.', [
                    'media_type' => $mediaType,
                    'media_id' => $media->getKey(),
                ]);
            }
        }

        $existingContentTrack = $this->findExistingContentTrack($media, $languageCode, $contentHash);
        if ($existingContentTrack instanceof SubtitleTrack) {
            return $existingContentTrack;
        }

        $directory = 'user-subtitles/'.$mediaType.'/'.$media->getKey();
        $path = $directory.'/'.Str::uuid().'.'.$subtitle['extension'];
        $disk = Storage::disk('local');

        try {
            $disk->makeDirectory($directory);
            if (! $disk->put($path, $subtitle['contents'])) {
                throw new \RuntimeException('The selected subtitle could not be saved to private storage.');
            }

            $languageName = self::LANGUAGES[$languageCode];
            $releaseName = trim((string) ($candidate['release_name'] ?? ''));
            $uploader = is_string($candidate['uploader'] ?? null)
                ? trim($candidate['uploader'])
                : '';
            $track = DB::transaction(function () use (
                $contentHash,
                $languageCode,
                $languageName,
                $media,
                $path,
                $providerName,
                $releaseName,
                $sourceKey,
                $subtitle,
                $uploader,
                $candidate,
            ): SubtitleTrack {
                return $media->subtitleTracks()->firstOrCreate(
                    [
                        'language' => $languageCode,
                        'content_hash' => $contentHash,
                    ],
                    [
                        'language_name' => $languageName,
                        'label' => mb_substr(
                            $releaseName === '' ? $languageName.' subtitles' : $languageName.' · '.$releaseName,
                            0,
                            180,
                        ),
                        'disk_path' => $path,
                        'provider' => $providerName,
                        'release_name' => $releaseName === '' ? null : mb_substr($releaseName, 0, 255),
                        'source_key' => $sourceKey,
                        'uploader' => $uploader === '' ? null : mb_substr($uploader, 0, 100),
                        'subtitle_format' => $subtitle['extension'],
                        'validation_status' => 'validated',
                        'translation_type' => is_string($candidate['translation_type'] ?? null)
                            ? $candidate['translation_type']
                            : null,
                    ],
                );
            });

            if ($track->disk_path !== $path && $disk->exists($path) && ! $disk->delete($path)) {
                Log::error('A duplicate subtitle file could not be removed after matching an existing track.', [
                    'path' => $path,
                    'track_id' => $track->getKey(),
                ]);
            }

            return $track;
        } catch (Throwable $exception) {
            if ($disk->exists($path) && ! $disk->delete($path)) {
                Log::error('A selected subtitle could not be removed after saving failed.', [
                    'path' => $path,
                    'exception' => $exception::class,
                ]);
            }

            throw $exception;
        }
    }

    private function findExistingContentTrack(
        Movie|Episode $media,
        string $languageCode,
        string $contentHash,
    ): ?SubtitleTrack {
        $tracks = $media->subtitleTracks()
            ->whereRaw('LOWER(language) = ?', [$languageCode])
            ->where('validation_status', 'validated')
            ->get();

        foreach ($tracks as $track) {
            if (is_string($track->content_hash) && hash_equals($track->content_hash, $contentHash)) {
                return $track;
            }

            if ($track->content_hash !== null) {
                continue;
            }

            $disk = Storage::disk('local');
            $root = realpath($disk->path(''));
            $path = realpath($disk->path($track->disk_path));
            if ($root === false
                || $path === false
                || ! str_starts_with($path, $root.DIRECTORY_SEPARATOR)
                || ! is_file($path)
                || ! is_readable($path)) {
                continue;
            }

            $existingHash = hash_file('sha256', $path);
            if (is_string($existingHash) && hash_equals($existingHash, $contentHash)) {
                return $track;
            }

            if ($existingHash === false) {
                Log::notice('An existing subtitle file could not be fingerprinted for duplicate detection.', [
                    'track_id' => $track->getKey(),
                ]);
            }
        }

        return null;
    }

    private function cacheKey(User $user, string $mediaType, int $mediaId, string $searchId): string
    {
        return "subtitle-search:{$user->getKey()}:{$mediaType}:{$mediaId}:{$searchId}";
    }

    private function legacySubtitlePath(Movie|Episode $media, string $language): ?string
    {
        if (SubtitleLanguage::normalize($media->subtitle_language) !== $language
            || ! is_string($media->subtitle_path)
            || ! in_array(strtolower(pathinfo($media->subtitle_path, PATHINFO_EXTENSION)), ['srt', 'vtt'], true)) {
            return null;
        }

        $path = $this->mediaLibrary->path($media->subtitle_path);

        return $path !== null && is_file($path) && is_readable($path) ? $path : null;
    }
}
