<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Episode;
use App\Models\Movie;
use App\Models\MovieImport;
use App\Models\Series;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\Process\ExecutableFinder;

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

    public function createMovie(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim($filters['q'] ?? '');

        $finder = new ExecutableFinder;

        return view('admin.library.create-movie', [
            'movies' => Movie::query()
                ->where('is_available', true)
                ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('filename', 'like', "%{$search}%");
                }))
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(12)
                ->withQueryString(),
            'search' => $search,
            'imports' => MovieImport::query()->latest()->limit(10)->get(),
            'importToolsReady' => ($finder->find((string) config('movie_imports.node')) !== null || is_executable((string) config('movie_imports.node')))
                && $finder->find('ffmpeg') !== null
                && $finder->find('ffprobe') !== null
                && is_file(base_path('node_modules/playwright-core/package.json'))
                && (config('movie_imports.cdp_url') || is_executable((string) config('movie_imports.chrome')) || $finder->find('google-chrome') || $finder->find('chromium') || $finder->find('chromium-browser')),
            'importBrowserHeaded' => (bool) (config('movie_imports.cdp_url') || getenv('DISPLAY')),
        ]);
    }

    public function createSeries(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim($filters['q'] ?? '');
        $selectedSeriesId = filter_var($request->query('series'), FILTER_VALIDATE_INT);

        return view('admin.library.create-series', [
            'series' => Series::query()
                ->withCount(['episodes as available_episodes_count' => fn (Builder $query) => $query->where('is_available', true)])
                ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%");
                }))
                ->orderBy('title')
                ->orderBy('id')
                ->paginate(12)
                ->withQueryString(),
            'seriesOptions' => Series::query()
                ->select(['id', 'title', 'slug', 'season_count', 'is_available'])
                ->orderBy('title')
                ->get(),
            'selectedSeriesId' => $selectedSeriesId === false ? null : $selectedSeriesId,
            'search' => $search,
        ]);
    }
}
