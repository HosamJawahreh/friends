<?php

namespace App\Http\Controllers;

use App\Models\MovieWatchProgress;
use App\Models\WatchProgress;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WatchHistoryController extends Controller
{
    public function index(Request $request): View
    {
        $episodeHistory = WatchProgress::query()
            ->where('user_id', $request->user()->id)
            ->where(function ($query): void {
                $query->where('position_seconds', '>', 0)
                    ->orWhereNotNull('completed_at');
            })
            ->with(['episode.series'])
            ->latest('updated_at')
            ->limit(12)
            ->get()
            ->map(fn (WatchProgress $progress): array => [
                'kind' => 'episode',
                'updated_at' => $progress->updated_at,
                'progress' => $progress,
                'episode' => $progress->episode,
            ]);

        $movieHistory = MovieWatchProgress::query()
            ->where('user_id', $request->user()->id)
            ->where(function ($query): void {
                $query->where('position_seconds', '>', 0)
                    ->orWhereNotNull('completed_at');
            })
            ->with('movie')
            ->latest('updated_at')
            ->limit(12)
            ->get()
            ->map(fn (MovieWatchProgress $progress): array => [
                'kind' => 'movie',
                'updated_at' => $progress->updated_at,
                'progress' => $progress,
                'movie' => $progress->movie,
            ]);

        $history = $episodeHistory->concat($movieHistory)
            ->sortByDesc(fn (array $item): mixed => $item['updated_at'])
            ->take(12)
            ->values();

        return view('watch-history.index', ['history' => $history]);
    }
}
