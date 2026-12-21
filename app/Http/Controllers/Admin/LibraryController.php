<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Episode;
use App\Models\Movie;
use App\Models\Series;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LibraryController extends Controller
{
    public function index(): View
    {
        return view('admin.library.index', [
            'movieCount' => Movie::query()->where('is_available', true)->count(),
            'seriesCount' => Series::query()->where('is_available', true)->count(),
            'episodeCount' => Episode::query()->where('is_available', true)->count(),
        ]);
    }

    public function createMovie(): View
    {
        return view('admin.library.create-movie', [
            'movies' => Movie::query()
                ->where('is_available', true)
                ->orderByDesc('created_at')
                ->paginate(12),
        ]);
    }

    public function createSeries(Request $request): View
    {
        $selectedSeriesId = filter_var($request->query('series'), FILTER_VALIDATE_INT);

        return view('admin.library.create-series', [
            'series' => Series::query()
                ->withCount(['episodes as available_episodes_count' => fn (Builder $query) => $query->where('is_available', true)])
                ->orderBy('title')
                ->get(),
            'selectedSeriesId' => $selectedSeriesId === false ? null : $selectedSeriesId,
        ]);
    }
}
