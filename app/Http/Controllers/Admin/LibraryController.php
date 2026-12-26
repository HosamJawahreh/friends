<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Episode;
use App\Models\Movie;
use App\Models\MovieImport;
use App\Models\Series;
use App\Models\SeriesImport;
use App\Models\User;
use App\Support\MovieImportReadiness;
use App\Support\MovieSourceRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class LibraryController extends Controller
{
    public function index(MovieImportReadiness $readiness): View
    {
        $libraryStats = Cache::remember('admin-library-overview-stats-v2', 15, function (): array {
            $stats = [
                'movieCount' => Movie::query()->where('is_available', true)->count(),
                'seriesCount' => Series::query()->where('is_available', true)->count(),
                'episodeCount' => Episode::query()->where('is_available', true)->count(),
                'userCount' => User::query()->count(),
                'pendingSetupCount' => User::query()->where('password_change_required', true)->count(),
                'activeImportCount' => MovieImport::query()->whereIn('status', ['queued', 'starting', 'running', 'finalizing', 'publishing'])->count()
                    + SeriesImport::query()->whereIn('status', ['queued', 'starting', 'running', 'finalizing'])->count(),
                'failedMovieImportCount' => MovieImport::query()->where('status', 'failed')->count(),
                'failedSeriesImportCount' => SeriesImport::query()->where('status', 'failed')->count(),
            ];
            $stats['failedImportCount'] = $stats['failedMovieImportCount'] + $stats['failedSeriesImportCount'];

            return $stats;
        });

        $recentMovieImports = MovieImport::query()
            ->latest('updated_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get(['title', 'status', 'progress_percent', 'updated_at'])
            ->map(fn (MovieImport $import): array => [
                'title' => $import->title,
                'type' => 'Movie',
                'status' => $import->status,
                'progress' => $import->progress_percent,
                'updated_at' => $import->updated_at,
                'url' => route('admin.library.movies.create', ['tab' => 'find']),
            ]);
        $recentSeriesImports = SeriesImport::query()
            ->latest('updated_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get(['title', 'status', 'progress_percent', 'updated_at'])
            ->map(fn (SeriesImport $import): array => [
                'title' => $import->title,
                'type' => 'Series',
                'status' => $import->status,
                'progress' => $import->progress_percent,
                'updated_at' => $import->updated_at,
                'url' => route('admin.library.series.create', ['tab' => 'find']),
            ]);

        return view('admin.library.index', [
            ...$libraryStats,
            'recentImports' => $recentMovieImports
                ->concat($recentSeriesImports)
                ->sortByDesc('updated_at')
                ->take(6)
                ->values(),
            'importReadiness' => $readiness->check(),
        ]);
    }

    public function createMovie(Request $request, MovieImportReadiness $readiness, MovieSourceRegistry $sources): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'source_title' => ['nullable', 'string', 'min:3', 'max:100'],
        ]);
        $search = trim($filters['q'] ?? '');
        $sourceTitle = trim($filters['source_title'] ?? '');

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
            'sourceTitle' => $sourceTitle,
            'imports' => MovieImport::query()->visibleInRecentDownloads()
                ->when(! $request->user()->is_admin, fn (Builder $query) => $query->where('user_id', $request->user()->id))
                ->latest()
                ->get(),
            'importReadiness' => $readiness->check(),
            'supportedProviderIds' => $sources->providerIds(),
        ]);
    }

    public function createSeries(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'import_query' => ['nullable', 'string', 'min:2', 'max:100'],
        ]);
        $search = trim($filters['q'] ?? '');
        $importQuery = trim($filters['import_query'] ?? '');
        $selectedSeriesId = filter_var($request->query('series'), FILTER_VALIDATE_INT);

        $viewData = [
            'search' => $search,
            'importQuery' => $importQuery,
            'seriesImports' => SeriesImport::query()
                ->needsAttention()
                ->when(! $request->user()->is_admin, fn (Builder $query) => $query->where('user_id', $request->user()->id))
                ->with(['series:id,title,slug', 'items' => fn ($query) => $query->orderBy('season_number')->orderBy('episode_number')])
                ->latest('id')
                ->limit(10)
                ->get(),
        ];

        if ($request->user()->can('manage-users')) {
            $viewData += [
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
                    ->withQueryString()
                    ->appends(['tab' => 'collection']),
                'seriesOptions' => Series::query()
                    ->select(['id', 'title', 'slug', 'season_count', 'is_available'])
                    ->orderBy('title')
                    ->get(),
                'selectedSeriesId' => $selectedSeriesId === false ? null : $selectedSeriesId,
            ];
        }

        return view('admin.library.create-series', $viewData);
    }
}
