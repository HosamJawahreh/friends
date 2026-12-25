<?php

namespace App\Http\Controllers;

use App\Models\Movie;
use App\Models\Series;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class CatalogController extends Controller
{
    public function index(Request $request): View
    {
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

        $movieIsLatest = $movieProgress !== null
            && ($episodeProgress === null || $movieProgress->updated_at->gt($episodeProgress->updated_at));

        $continueWatching = null;
        if ($movieIsLatest) {
            $duration = (float) ($movieProgress->duration_seconds ?? 0);
            $percent = $duration > 0
                ? min(100, (int) round((float) $movieProgress->position_seconds / $duration * 100))
                : 0;
            $continueWatching = [
                'title' => $movieProgress->movie->title,
                'subtitle' => 'Movie',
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
                'title' => $episode->title,
                'subtitle' => sprintf(
                    '%s · S%02dE%02d',
                    $episode->series?->title ?? 'Friends',
                    $episode->season_number,
                    $episode->episode_number,
                ),
                'url' => route('episodes.show', $episode),
                'poster_url' => route('episodes.poster', $episode),
                'percent' => $percent,
            ];
        }

        $recentMedia = collect();
        Movie::query()
            ->where('is_available', true)
            ->latest('created_at')
            ->limit(6)
            ->get(['id', 'title', 'created_at'])
            ->each(function (Movie $movie) use ($recentMedia): void {
                $recentMedia->push([
                    'title' => $movie->title,
                    'url' => route('movies.show', $movie),
                    'poster_url' => route('movies.poster', ['movie' => $movie, 'library' => 1]),
                    'created_at' => $movie->created_at,
                ]);
            });
        Series::query()
            ->where('is_available', true)
            ->latest('created_at')
            ->limit(6)
            ->get(['id', 'title', 'slug', 'created_at'])
            ->each(function (Series $series) use ($recentMedia): void {
                $recentMedia->push([
                    'title' => $series->title,
                    'url' => route('series.show', $series),
                    'poster_url' => route('series.poster', $series),
                    'created_at' => $series->created_at,
                ]);
            });
        $recentMedia = $recentMedia
            ->sortByDesc(fn (array $item): mixed => $item['created_at'])
            ->take(8)
            ->values();

        $friendsSeries = Series::query()->where('slug', 'friends')->firstOrFail();
        abort_unless($friendsSeries->is_available, 404);
        $seasonCounts = $this->availableSeasonCounts($friendsSeries);

        return view('catalog.index', [
            'continueWatching' => $continueWatching,
            'recentMedia' => $recentMedia,
            'seasonCounts' => $seasonCounts,
        ]);
    }

    public function season(Request $request, int $season): View
    {
        abort_unless($season >= 1 && $season <= 10, 404);

        $friendsSeries = Series::query()->where('slug', 'friends')->firstOrFail();
        $search = trim((string) $request->query('q', ''));

        $episodes = $friendsSeries->episodes()
            ->where('is_available', true)
            ->where('season_number', $season)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('filename', 'like', "%{$search}%");
                });
            })
            ->select(['id', 'season_number', 'episode_number', 'title'])
            ->with(['watchProgress' => fn ($query) => $query->where('user_id', $request->user()->id)])
            ->orderBy('episode_number')
            ->get();

        $totalEpisodes = $friendsSeries->episodes()
            ->where('is_available', true)
            ->where('season_number', $season)
            ->count();
        $seasonCounts = $this->availableSeasonCounts($friendsSeries);

        return view('catalog.season', [
            'episodes' => $episodes,
            'season' => $season,
            'totalEpisodes' => $totalEpisodes,
            'seasonCounts' => $seasonCounts,
            'search' => $search,
        ]);
    }

    private function availableSeasonCounts(Series $series): Collection
    {
        return $series->episodes()
            ->where('is_available', true)
            ->selectRaw('season_number, count(*) as episode_count')
            ->groupBy('season_number')
            ->pluck('episode_count', 'season_number');
    }
}
