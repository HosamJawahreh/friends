<?php

namespace App\Http\Controllers;

use App\Models\Movie;
use App\Models\SubtitleTrack;
use App\Support\MediaSubtitleInspector;
use App\Support\PrivateMediaLibrary;
use App\Support\SubtitleAwareMediaDownload;
use App\Support\SubtitleChoiceResolver;
use App\Support\SubtitleDownloadException;
use App\Support\SubtitleLanguage;
use App\Support\SubtitleSearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MovieController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'type' => ['nullable', 'in:all,movies,series'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $type = $filters['type'] ?? 'all';
        $search = trim($filters['q'] ?? '');

        $movies = DB::table('movies')
            ->where('is_available', true)
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('filename', 'like', "%{$search}%");
                });
            })
            ->select(['id', 'title', 'poster_path', 'created_at'])
            ->selectRaw("'movie' as media_type, NULL as slug");
        $series = DB::table('series')
            ->where('is_available', true)
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            })
            ->select(['id', 'title', 'poster_path', 'created_at'])
            ->selectRaw("'series' as media_type, slug");

        $libraryItems = match ($type) {
            'movies' => $movies,
            'series' => $series,
            default => $movies->unionAll($series),
        };

        $items = DB::query()
            ->fromSub($libraryItems, 'library_items')
            ->orderByDesc('created_at')
            ->orderByDesc('media_type')
            ->orderByDesc('id')
            ->simplePaginate(24)
            ->withQueryString();

        $pageItems = $items->getCollection();
        $movieIds = $pageItems->where('media_type', 'movie')->pluck('id');
        $seriesIds = $pageItems->where('media_type', 'series')->pluck('id', 'slug');
        $movieProgress = $request->user()->movieWatchProgress()
            ->whereIn('movie_id', $movieIds)
            ->get(['id', 'movie_id', 'position_seconds', 'completed_at'])
            ->keyBy('movie_id');
        $favoriteMovieIds = $request->user()->favoriteMovies()
            ->whereIn('movies.id', $movieIds)
            ->pluck('movies.id')
            ->flip();
        $favoriteSeriesIds = $request->user()->favoriteSeries()
            ->whereIn('series.id', $seriesIds->values())
            ->pluck('series.id')
            ->flip();
        $seriesProgress = $request->user()->watchProgress()
            ->whereNull('completed_at')
            ->where('position_seconds', '>', 0)
            ->whereHas('episode', fn (Builder $query) => $query
                ->whereIn('series_id', $seriesIds->values())
                ->where('is_available', true))
            ->with('episode:id,series_id,title,season_number,episode_number')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get(['id', 'episode_id', 'position_seconds', 'completed_at', 'updated_at'])
            ->unique(fn ($progress) => $progress->episode->series_id)
            ->keyBy(fn ($progress) => $progress->episode->series_id);

        $items->setCollection($pageItems->map(function (object $item) use ($favoriteMovieIds, $favoriteSeriesIds, $movieProgress, $seriesIds, $seriesProgress): object {
            if ($item->media_type === 'movie') {
                $item->progress = $movieProgress->get($item->id);
                $item->resume_episode = null;
                $item->is_favorited = $favoriteMovieIds->has($item->id);

                return $item;
            }

            $seriesId = $seriesIds->get($item->slug);
            $item->progress = $seriesId === null ? null : $seriesProgress->get($seriesId);
            $item->resume_episode = $item->progress?->episode;
            $item->is_favorited = $favoriteSeriesIds->has($seriesId);

            return $item;
        }));

        $episodeProgress = $request->user()->watchProgress()
            ->whereNull('completed_at')
            ->where('position_seconds', '>', 0)
            ->whereHas('episode', fn (Builder $query) => $query
                ->where('is_available', true)
                ->whereHas('series', fn (Builder $query) => $query->where('is_available', true)))
            ->with([
                'episode:id,series_id,title,season_number,episode_number',
                'episode.series:id,title,slug',
            ])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first(['id', 'episode_id', 'position_seconds', 'duration_seconds', 'updated_at']);
        $movieProgress = $request->user()->movieWatchProgress()
            ->whereNull('completed_at')
            ->where('position_seconds', '>', 0)
            ->whereHas('movie', fn (Builder $query) => $query->where('is_available', true))
            ->with('movie:id,title')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first(['id', 'movie_id', 'position_seconds', 'duration_seconds', 'updated_at']);

        $continueWatching = null;
        if ($movieProgress !== null
            && ($episodeProgress === null || $movieProgress->updated_at->gt($episodeProgress->updated_at))) {
            $duration = (float) ($movieProgress->duration_seconds ?? 0);
            $continueWatching = [
                'title' => $movieProgress->movie->title,
                'subtitle' => 'Movie',
                'url' => route('movies.show', $movieProgress->movie),
                'poster_url' => route('movies.poster', ['movie' => $movieProgress->movie, 'library' => 1]),
                'percent' => $duration > 0
                    ? min(100, (int) round((float) $movieProgress->position_seconds / $duration * 100))
                    : 0,
            ];
        } elseif ($episodeProgress !== null) {
            $duration = (float) ($episodeProgress->duration_seconds ?? 0);
            $episode = $episodeProgress->episode;
            $continueWatching = [
                'title' => $episode->title,
                'subtitle' => sprintf(
                    '%s · S%02dE%02d',
                    $episode->series?->title ?? 'Friends',
                    $episode->season_number,
                    $episode->episode_number,
                ),
                'url' => route('episodes.show', $episode),
                'poster_url' => route('episodes.poster', $episode),
                'percent' => $duration > 0
                    ? min(100, (int) round((float) $episodeProgress->position_seconds / $duration * 100))
                    : 0,
            ];
        }

        return view('movies.index', [
            'items' => $items,
            'type' => $type,
            'search' => $search,
            'continueWatching' => $continueWatching,
        ]);
    }

    public function show(
        Request $request,
        Movie $movie,
        SubtitleSearchService $subtitleSearch,
        PrivateMediaLibrary $mediaLibrary,
        MediaSubtitleInspector $subtitleInspector,
        SubtitleChoiceResolver $subtitleChoiceResolver,
    ): View {
        abort_unless($movie->is_available, 404);

        $progress = $request->user()->movieWatchProgress()
            ->where('movie_id', $movie->id)
            ->first();
        $subtitleTracks = $movie->subtitleTracks()
            ->where('validation_status', 'validated')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(function (SubtitleTrack $track) use ($mediaLibrary): bool {
                $path = $mediaLibrary->path($track->disk_path);

                return $path !== null
                    && is_file($path)
                    && is_readable($path)
                    && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['srt', 'vtt'], true);
            })
            ->unique(fn (SubtitleTrack $track): string => SubtitleLanguage::normalize($track->language) ?? strtolower($track->language))
            ->values();
        $legacySubtitlePath = $movie->subtitle_path
            ? $mediaLibrary->path($movie->subtitle_path)
            : null;
        $legacySubtitleAvailable = $legacySubtitlePath !== null
            && is_file($legacySubtitlePath)
            && is_readable($legacySubtitlePath)
            && in_array(strtolower(pathinfo($legacySubtitlePath, PATHINFO_EXTENSION)), ['srt', 'vtt'], true);
        $legacySubtitleLanguage = $legacySubtitleAvailable
            ? SubtitleLanguage::normalize($movie->subtitle_language)
            : null;
        $subtitleMetadata = $movie->source_metadata ?? [];
        $legacySubtitleIsOriginal = ! (($subtitleMetadata['subtitle_status'] ?? null) === 'attached'
            && is_array($subtitleMetadata['subtitle_metadata'] ?? null));
        $inspection = $subtitleInspector->inspect($movie);
        $embeddedSubtitleStreams = array_values(array_filter(
            $inspection['streams'],
            static fn (array $stream): bool => $stream['playable'] && $stream['language'] !== null,
        ));
        $burnedInLanguage = $inspection['burned_in_language'];
        if ($legacySubtitleLanguage !== null && in_array(
            $legacySubtitleLanguage,
            [...array_column($embeddedSubtitleStreams, 'language'), $burnedInLanguage],
            true,
        )) {
            $legacySubtitleLanguage = null;
        }
        $legacySubtitleIsOriginal = $legacySubtitleLanguage !== null && $legacySubtitleIsOriginal;
        $originalSubtitleLanguage = $legacySubtitleIsOriginal ? $legacySubtitleLanguage : null;
        $originalLanguages = collect($embeddedSubtitleStreams)
            ->pluck('language')
            ->push($burnedInLanguage)
            ->push($originalSubtitleLanguage)
            ->push($legacySubtitleLanguage)
            ->filter()
            ->unique()
            ->all();
        $subtitleTracks = $subtitleTracks
            ->reject(fn (SubtitleTrack $track): bool => in_array(
                SubtitleLanguage::normalize($track->language),
                $originalLanguages,
                true,
            ))
            ->values();
        $legacySubtitleUrl = $legacySubtitleLanguage !== null ? route('movies.subtitle', $movie) : null;
        $subtitleInspectionAvailable = $inspection['status'] === 'available'
            && ($inspection['streams'] === []
                || $embeddedSubtitleStreams !== []
                || $burnedInLanguage !== null);
        $requestedSubtitleChoice = $request->session()->get('selected_subtitle_choice');
        $selectedSubtitleChoice = $subtitleChoiceResolver->resolve(
            $request->user()->preferred_subtitle_language,
            $subtitleTracks,
            $originalSubtitleLanguage,
            $legacySubtitleLanguage,
            $legacySubtitleIsOriginal,
            $embeddedSubtitleStreams,
            $burnedInLanguage,
            is_string($requestedSubtitleChoice) ? $requestedSubtitleChoice : null,
            $subtitleInspectionAvailable,
        );
        $selectedTrack = preg_match('/\Atrack-([1-9][0-9]*)\z/', $selectedSubtitleChoice, $matches) === 1
            ? $subtitleTracks->first(
                fn (SubtitleTrack $track): bool => (int) $track->getKey() === (int) $matches[1],
            )
            : null;
        $selectedEmbeddedStream = preg_match('/\Aembedded-(\d+)\z/', $selectedSubtitleChoice, $embeddedMatch) === 1
            ? collect($embeddedSubtitleStreams)->firstWhere('index', (int) $embeddedMatch[1])
            : null;
        $subtitleUrl = match (true) {
            $selectedSubtitleChoice === 'legacy' => $legacySubtitleUrl,
            is_array($selectedEmbeddedStream) => route('movies.embedded-subtitles.show', [$movie, $selectedEmbeddedStream['index']]),
            $selectedTrack instanceof SubtitleTrack => route('movies.subtitle-tracks.show', [$movie, $selectedTrack]),
            default => null,
        };
        $subtitleLanguages = $subtitleSearch->languageOptions();
        $subtitleLanguage = $selectedTrack instanceof SubtitleTrack
            ? (SubtitleLanguage::normalize($selectedTrack->language) ?? strtolower($selectedTrack->language))
            : ($selectedSubtitleChoice === 'legacy'
                ? $legacySubtitleLanguage
                : ($selectedEmbeddedStream['language'] ?? ($selectedSubtitleChoice === 'burned-in' ? $burnedInLanguage : 'en')));
        $subtitleLabel = $selectedTrack instanceof SubtitleTrack
            ? ($selectedTrack->label ?: ($selectedTrack->language_name ?: strtoupper($subtitleLanguage)))
            : (in_array($selectedSubtitleChoice, ['legacy', 'burned-in'], true)
                || str_starts_with($selectedSubtitleChoice, 'embedded-')
                ? ($subtitleLanguages[$subtitleLanguage] ?? strtoupper((string) $subtitleLanguage))
                : 'Subtitles');

        return view('movies.show', [
            'movie' => $movie,
            'progress' => $progress,
            'isFavorited' => $request->user()->favoriteMovies()->whereKey($movie->getKey())->exists(),
            'subtitleTracks' => $subtitleTracks,
            'selectedSubtitleChoice' => $selectedSubtitleChoice,
            'subtitleUrl' => $subtitleUrl,
            'subtitleLanguage' => $subtitleLanguage,
            'subtitleLabel' => $subtitleLabel,
            'legacySubtitleUrl' => $legacySubtitleUrl,
            'legacySubtitleLanguage' => $legacySubtitleLanguage,
            'legacySubtitleIsOriginal' => $legacySubtitleIsOriginal,
            'embeddedSubtitleStreams' => $embeddedSubtitleStreams,
            'burnedInLanguage' => $burnedInLanguage,
            'subtitleInspectionAvailable' => $subtitleInspectionAvailable,
            'originalSubtitleLanguages' => $originalLanguages,
            'subtitleLanguages' => $subtitleLanguages,
        ]);
    }

    public function poster(Request $request, Movie $movie, PrivateMediaLibrary $mediaLibrary): BinaryFileResponse|RedirectResponse
    {
        abort_unless($movie->is_available, 404);

        if ($request->boolean('library')) {
            $candidatePaths = [];

            if (is_string($movie->poster_path) && strtolower(pathinfo($movie->poster_path, PATHINFO_EXTENSION)) === 'webp') {
                $candidatePaths[] = $movie->poster_path;
            }

            $videoPath = pathinfo($movie->disk_path);
            $candidatePaths[] = $videoPath['dirname'].'/'.$videoPath['filename'].'.poster.webp';

            foreach (array_unique($candidatePaths) as $candidatePath) {
                $posterPath = $mediaLibrary->path($candidatePath);

                if ($posterPath !== null && is_file($posterPath) && is_readable($posterPath)) {
                    return response()->file($posterPath, [
                        'Cache-Control' => 'private, no-store',
                        'X-Content-Type-Options' => 'nosniff',
                    ])->setPrivate();
                }
            }
        }

        return redirect(asset('images/backgrounds/cinematic-movie-placeholder.webp'));
    }

    public function stream(Request $request, Movie $movie, PrivateMediaLibrary $mediaLibrary): BinaryFileResponse|StreamedResponse
    {
        abort_unless($movie->is_available, 404);

        $rangeHeader = $request->header('Range');

        if ($rangeHeader === null) {
            return $mediaLibrary->binaryStream($movie->disk_path);
        }

        return $mediaLibrary->stream($movie->disk_path, $rangeHeader);
    }

    public function download(
        Request $request,
        Movie $movie,
        SubtitleAwareMediaDownload $mediaDownload,
    ): BinaryFileResponse|RedirectResponse|StreamedResponse {
        abort_unless($movie->is_available, 404);
        $selection = $request->validate([
            'subtitle' => ['sometimes', 'string', 'regex:/\A(?:off|legacy|burned-in|unknown|embedded-[0-9]+|track-[1-9][0-9]*)\z/'],
        ])['subtitle'] ?? 'off';
        $filename = Str::slug($movie->title);
        $filename = $filename === '' ? 'movie-'.$movie->getKey() : $filename;

        try {
            return $mediaDownload->download($movie, $selection, $filename);
        } catch (SubtitleDownloadException $exception) {
            return redirect()
                ->route('movies.show', $movie)
                ->with('subtitle_download_error', $exception->getMessage())
                ->with('selected_subtitle_choice', $selection);
        }

    }

    public function subtitle(Movie $movie, PrivateMediaLibrary $mediaLibrary): Response
    {
        abort_unless($movie->is_available && $movie->subtitle_path, 404);
        $path = $mediaLibrary->path($movie->subtitle_path);
        abort_unless($path !== null && is_file($path) && is_readable($path), 404);

        $contents = File::get($path);
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'srt') {
            $contents = preg_replace('/^(\d{2}:\d{2}:\d{2}),(\d{3}) --> (\d{2}:\d{2}:\d{2}),(\d{3})/m', '$1.$2 --> $3.$4', $contents) ?? $contents;
            $contents = "WEBVTT\n\n".ltrim($contents, "\xEF\xBB\xBF \t\n\r\0\x0B");
        }

        return response($contents, 200, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'text/vtt; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
