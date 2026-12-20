<?php

namespace App\Http\Controllers;

use App\Models\Episode;
use App\Models\Movie;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class CatalogController extends Controller
{
    public function index(Request $request): View
    {
        $selectedSeason = filter_var($request->query('season'), FILTER_VALIDATE_INT);
        $selectedSeason = $selectedSeason >= 1 && $selectedSeason <= 10 ? $selectedSeason : null;
        $search = trim((string) $request->query('q', ''));

        $episodes = collect();

        if ($search !== '' || $selectedSeason !== null) {
            $episodes = Episode::query()
                ->where('is_available', true)
                ->when($selectedSeason, fn (Builder $query) => $query->where('season_number', $selectedSeason))
                ->when($search !== '', function (Builder $query) use ($search): void {
                    $query->where(function (Builder $query) use ($search): void {
                        $query->where('title', 'like', "%{$search}%")
                            ->orWhere('filename', 'like', "%{$search}%");
                    });
                })
                ->with(['watchProgress' => fn ($query) => $query->where('user_id', $request->user()->id)])
                ->orderBy('season_number')
                ->orderBy('episode_number')
                ->get();
        }

        $movies = Movie::query()
            ->where('is_available', true)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('filename', 'like', "%{$search}%");
                });
            })
            ->with(['watchProgress' => fn (HasMany $query) => $query->where('user_id', $request->user()->id)])
            ->latest()
            ->get();

        $episodeProgress = $request->user()->watchProgress()
            ->whereNull('completed_at')
            ->where('position_seconds', '>', 0)
            ->whereHas('episode', fn (Builder $query) => $query->where('is_available', true))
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

        $seasonCounts = $this->availableSeasonCounts();

        return view('catalog.index', [
            'episodes' => $episodes,
            'movies' => $movies,
            'continueWatching' => $continueWatching,
            'seasonCounts' => $seasonCounts,
            'selectedSeason' => $selectedSeason,
            'search' => $search,
        ]);
    }

    public function season(Request $request, int $season): View
    {
        abort_unless($season >= 1 && $season <= 10, 404);

        $search = trim((string) $request->query('q', ''));

        $episodes = Episode::query()
            ->where('is_available', true)
            ->where('season_number', $season)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('filename', 'like', "%{$search}%");
                });
            })
            ->with(['watchProgress' => fn ($query) => $query->where('user_id', $request->user()->id)])
            ->orderBy('episode_number')
            ->get();

        $totalEpisodes = Episode::query()
            ->where('is_available', true)
            ->where('season_number', $season)
            ->count();
        $seasonCounts = $this->availableSeasonCounts();

        return view('catalog.season', [
            'episodes' => $episodes,
            'season' => $season,
            'totalEpisodes' => $totalEpisodes,
            'seasonCounts' => $seasonCounts,
            'search' => $search,
        ]);
    }

    private function availableSeasonCounts(): Collection
    {
        return Episode::query()
            ->where('is_available', true)
            ->selectRaw('season_number, count(*) as episode_count')
            ->groupBy('season_number')
            ->pluck('episode_count', 'season_number');
    }
}
