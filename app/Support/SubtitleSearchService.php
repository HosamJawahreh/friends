<?php

namespace App\Support;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\SubtitleTrack;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class SubtitleSearchService
{
    private const LANGUAGES = [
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
        private SubdlSubtitleProvider $primaryProvider,
        private SubsourceSubtitleProvider $secondaryProvider,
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
     *     results: list<array{index: int, language: string, language_code: string, label: string, filename: string, provider: string, release_name: string, uploader: ?string}>
     * }
     */
    public function searchMovie(User $user, Movie $movie, ?string $language): array
    {
        $metadata = $movie->source_metadata ?? [];
        $year = is_numeric($metadata['year'] ?? null) ? (int) $metadata['year'] : null;
        $imdbId = $metadata['imdb_id'] ?? $metadata['imdb'] ?? null;
        $releaseName = trim($movie->filename);

        return $this->search(
            $user,
            'movie',
            (int) $movie->getKey(),
            $movie->title,
            $year,
            is_string($imdbId) ? $imdbId : null,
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
     *     results: list<array{index: int, language: string, language_code: string, label: string, filename: string, provider: string, release_name: string, uploader: ?string}>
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
        $releaseName = trim($episode->filename);

        return $this->search(
            $user,
            'episode',
            (int) $episode->getKey(),
            $series->title,
            $year,
            is_string($imdbId) ? $imdbId : null,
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
     *     results: list<array{index: int, language: string, language_code: string, label: string, filename: string, provider: string, release_name: string, uploader: ?string}>
     * }
     */
    private function search(
        User $user,
        string $mediaType,
        int $mediaId,
        string $title,
        ?int $year,
        ?string $imdbId,
        ?int $seasonNumber,
        ?int $episodeNumber,
        ?string $language,
        ?string $releaseName,
    ): array {
        $languageCode = $language === null || $language === 'all' ? null : strtolower($language);
        $primaryResult = $this->primaryProvider->searchCandidates(
            $title,
            $year,
            $imdbId,
            $seasonNumber,
            $episodeNumber,
            $languageCode,
            $releaseName,
        );
        $providerResults = [$primaryResult];
        if ($languageCode !== null) {
            $providerResults[] = $this->secondaryProvider->searchCandidates(
                $title,
                $year,
                $imdbId,
                $seasonNumber,
                $episodeNumber,
                $languageCode,
                $releaseName,
            );
        }

        $candidates = [];
        foreach ($providerResults as $providerResult) {
            array_push($candidates, ...$providerResult['results']);
        }
        $candidates = array_values(array_filter($candidates, function (array $candidate) use ($languageCode): bool {
            $candidateLanguage = is_string($candidate['language'] ?? null)
                ? strtolower(trim($candidate['language']))
                : '';

            return array_key_exists($candidateLanguage, self::LANGUAGES)
                && ($languageCode === null || $candidateLanguage === $languageCode);
        }));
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

        if ($languageCode === 'ar' && $this->hasLegacyArabicSubtitle($media)) {
            throw ValidationException::withMessages([
                'candidate' => 'The original Arabic subtitle is already available.',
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
            'SubDL' => $this->primaryProvider,
            'SubSource' => $this->secondaryProvider,
            default => abort(404),
        };
        $subtitle = $provider->downloadCandidate($candidate, $seasonNumber, $episodeNumber);
        if ($subtitle === null) {
            throw ValidationException::withMessages([
                'candidate' => 'The selected subtitle could not be downloaded or validated. Search again and choose another result.',
            ]);
        }

        $contentHash = hash('sha256', $subtitle['contents']);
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

    private function hasLegacyArabicSubtitle(Movie|Episode $media): bool
    {
        if (strtolower((string) $media->subtitle_language) !== 'ar'
            || ! is_string($media->subtitle_path)
            || $media->subtitle_path === ''
            || ! in_array(strtolower(pathinfo($media->subtitle_path, PATHINFO_EXTENSION)), ['srt', 'vtt'], true)) {
            return false;
        }

        return Storage::disk('local')->exists($media->subtitle_path);
    }

    private function cacheKey(User $user, string $mediaType, int $mediaId, string $searchId): string
    {
        return "subtitle-search:{$user->getKey()}:{$mediaType}:{$mediaId}:{$searchId}";
    }
}
