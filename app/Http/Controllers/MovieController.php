<?php

namespace App\Http\Controllers;

use App\Models\Movie;
use App\Models\Series;
use App\Support\PrivateMediaLibrary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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
            ->select(['id', 'title', 'description', 'poster_path', 'created_at'])
            ->selectRaw("'movie' as media_type, NULL as slug, filename");
        $series = DB::table('series')
            ->where('is_available', true)
            ->select(['id', 'title', 'description', 'poster_path', 'created_at'])
            ->selectRaw("'series' as media_type, slug, NULL as filename");

        $items = DB::query()
            ->fromSub($movies->unionAll($series), 'library_items')
            ->when($type === 'movies', fn ($query) => $query->where('media_type', 'movie'))
            ->when($type === 'series', fn ($query) => $query->where('media_type', 'series'))
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('filename', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('media_type')
            ->orderByDesc('id')
            ->simplePaginate(24)
            ->withQueryString();

        $pageItems = $items->getCollection();
        $movieIds = $pageItems->where('media_type', 'movie')->pluck('id');
        $seriesSlugs = $pageItems->where('media_type', 'series')->pluck('slug');
        $movieProgress = $request->user()->movieWatchProgress()
            ->whereIn('movie_id', $movieIds)
            ->get()
            ->keyBy('movie_id');
        $seriesIds = Series::query()->whereIn('slug', $seriesSlugs)->pluck('id', 'slug');
        $seriesProgress = $request->user()->watchProgress()
            ->whereNull('completed_at')
            ->where('position_seconds', '>', 0)
            ->whereHas('episode', fn (Builder $query) => $query
                ->whereIn('series_id', $seriesIds->values())
                ->where('is_available', true))
            ->with('episode')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get()
            ->unique(fn ($progress) => $progress->episode->series_id)
            ->keyBy(fn ($progress) => $progress->episode->series_id);

        $items->setCollection($pageItems->map(function (object $item) use ($movieProgress, $seriesIds, $seriesProgress): object {
            if ($item->media_type === 'movie') {
                $item->progress = $movieProgress->get($item->id);
                $item->resume_episode = null;

                return $item;
            }

            $seriesId = $seriesIds->get($item->slug);
            $item->progress = $seriesId === null ? null : $seriesProgress->get($seriesId);
            $item->resume_episode = $item->progress?->episode;

            return $item;
        }));

        $episodeProgress = $request->user()->watchProgress()
            ->whereNull('completed_at')
            ->where('position_seconds', '>', 0)
            ->whereHas('episode', fn (Builder $query) => $query
                ->where('is_available', true)
                ->whereHas('series', fn (Builder $query) => $query->where('is_available', true)))
            ->with('episode.series')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();
        $movieProgress = $request->user()->movieWatchProgress()
            ->whereNull('completed_at')
            ->where('position_seconds', '>', 0)
            ->whereHas('movie', fn (Builder $query) => $query->where('is_available', true))
            ->with('movie')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        $continueWatching = null;
        $movieIsLatest = $movieProgress !== null
            && ($episodeProgress === null || $movieProgress->updated_at->gt($episodeProgress->updated_at));

        if ($movieIsLatest) {
            $duration = (float) ($movieProgress->duration_seconds ?? 0);
            $percent = $duration > 0
                ? min(100, (int) round((float) $movieProgress->position_seconds / $duration * 100))
                : 0;
            $continueWatching = [
                'type' => 'movie',
                'title' => $movieProgress->movie->title,
                'subtitle' => 'Continue watching',
                'url' => route('movies.show', $movieProgress->movie),
                'poster_url' => route('movies.poster', ['movie' => $movieProgress->movie, 'library' => 1]),
                'percent' => $percent,
            ];
        } elseif ($episodeProgress !== null) {
            $duration = (float) ($episodeProgress->duration_seconds ?? 0);
            $percent = $duration > 0
                ? min(100, (int) round((float) $episodeProgress->position_seconds / $duration * 100))
                : 0;
            $episode = $episodeProgress->episode;
            $continueWatching = [
                'type' => 'episode',
                'title' => $episode->title,
                'subtitle' => sprintf(
                    '%s · S%02dE%02d',
                    $episode->series->title,
                    $episode->season_number,
                    $episode->episode_number,
                ),
                'url' => route('episodes.show', $episode),
                'poster_url' => route('episodes.poster', $episode),
                'percent' => $percent,
            ];
        }

        return view('movies.index', [
            'items' => $items,
            'type' => $type,
            'search' => $search,
            'continueWatching' => $continueWatching,
        ]);
    }

    public function show(Request $request, Movie $movie): View
    {
        abort_unless($movie->is_available, 404);

        $progress = $request->user()->movieWatchProgress()
            ->where('movie_id', $movie->id)
            ->first();

        return view('movies.show', [
            'movie' => $movie,
            'progress' => $progress,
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
