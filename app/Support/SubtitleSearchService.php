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
     *     results: list<array{index: int, language: string, label: string, filename: string}>
     * }
     */
    public function searchMovie(User $user, Movie $movie, ?string $language): array
    {
        $metadata = $movie->source_metadata ?? [];
        $year = is_numeric($metadata['year'] ?? null) ? (int) $metadata['year'] : null;
        $imdbId = $metadata['imdb_id'] ?? $metadata['imdb'] ?? null;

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
        );
    }

    /**
     * @return array{
     *     status: 'available'|'no_match'|'not_configured'|'unavailable',
     *     search_id: string|null,
     *     partial: bool,
     *     results: list<array{index: int, language: string, label: string, filename: string}>
     * }
     */
    public function searchEpisode(User $user, Episode $episode, ?string $language): array
    {
        $episode->loadMissing('series');
        $series = $episode->series;
        abort_unless($series !== null, 404);

        return $this->search(
            $user,
            'episode',
            (int) $episode->getKey(),
            $series->title,
            null,
            null,
            $episode->season_number,
            $episode->episode_number,
            $language,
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
     *     results: list<array{index: int, language: string, label: string, filename: string}>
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
    ): array {
        $languageCode = $language === null || $language === 'all' ? null : strtolower($language);
        $primaryResult = $this->primaryProvider->searchCandidates(
            $title,
            $year,
            $imdbId,
            $seasonNumber,
            $episodeNumber,
            $languageCode,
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
            );
        }

        $candidates = [];
        foreach ($providerResults as $providerResult) {
            array_push($candidates, ...$providerResult['results']);
        }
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
            $releaseName = trim($candidate['release_name']);
            $results[] = [
                'index' => $index,
                'language' => $candidate['language_label'],
                'label' => $releaseName === ''
                    ? $candidate['language_label'].' subtitles'
                    : $candidate['language_label'].' · '.$releaseName,
                'filename' => $candidate['filename'],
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
        $providerName = (string) ($candidate['provider'] ?? '');
        $sourceIdentifier = match ($providerName) {
            'SubDL' => $candidate['url'] ?? '',
            'SubSource' => $candidate['subtitle_id'] ?? '',
            default => '',
        };
        abort_unless($sourceIdentifier !== '', 404);
        $sourceKey = hash('sha256', $mediaType.':'.$media->getKey().':'.$providerName.':'.$sourceIdentifier);
        $existingTrack = $media->subtitleTracks()->where('source_key', $sourceKey)->first();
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

        $directory = 'user-subtitles/'.$mediaType.'/'.$media->getKey();
        $path = $directory.'/'.Str::uuid().'.'.$subtitle['extension'];
        $disk = Storage::disk('local');

        try {
            $disk->makeDirectory($directory);
            if (! $disk->put($path, $subtitle['contents'])) {
                throw new \RuntimeException('The selected subtitle could not be saved to private storage.');
            }

            return DB::transaction(function () use ($candidate, $media, $path, $sourceKey, $providerName): SubtitleTrack {
                $languageLabel = trim((string) ($candidate['language_label'] ?? 'Subtitles'));
                $releaseName = trim((string) ($candidate['release_name'] ?? ''));

                return $media->subtitleTracks()->create([
                    'language' => (string) ($candidate['language'] ?? 'und'),
                    'label' => mb_substr(
                        $releaseName === '' ? $languageLabel.' subtitles' : $languageLabel.' · '.$releaseName,
                        0,
                        180,
                    ),
                    'disk_path' => $path,
                    'provider' => $providerName,
                    'release_name' => $releaseName === '' ? null : mb_substr($releaseName, 0, 255),
                    'source_key' => $sourceKey,
                ]);
            });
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

    private function cacheKey(User $user, string $mediaType, int $mediaId, string $searchId): string
    {
        return "subtitle-search:{$user->getKey()}:{$mediaType}:{$mediaId}:{$searchId}";
    }
}
