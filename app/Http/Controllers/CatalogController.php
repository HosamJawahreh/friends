<?php

namespace App\Http\Controllers;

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
            ->with('episode')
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

        $continueWatching = $movieIsLatest
            ? [
                'type' => 'movie',
                'progress' => $movieProgress,
                'media' => $movieProgress->movie,
            ]
            : ($episodeProgress === null ? null : [
                'type' => 'episode',
                'progress' => $episodeProgress,
                'media' => $episodeProgress->episode,
            ]);

        $friendsSeries = Series::query()->where('slug', 'friends')->firstOrFail();
        abort_unless($friendsSeries->is_available, 404);
        $seasonCounts = $this->availableSeasonCounts($friendsSeries);

        return view('catalog.index', [
            'continueWatching' => $continueWatching,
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
