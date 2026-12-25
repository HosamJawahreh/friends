<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Series;
use App\Models\SeriesImport;
use App\Support\FilmohubSeriesProvider;
use App\Support\SeriesImportProcessInspector;
use App\Support\SeriesImportProcessLauncher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;

class SeriesImportController extends Controller
{
    public function search(Request $request, FilmohubSeriesProvider $provider): View|RedirectResponse
    {
        $validated = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
        ]);

        try {
            $catalog = $provider->inspect($validated['url']);
        } catch (RuntimeException $exception) {
            return back()->withInput()->withErrors(['url' => $exception->getMessage()]);
        }

        return view('admin.library.series-import-preview', ['catalog' => $catalog]);
    }

    public function store(
        Request $request,
        FilmohubSeriesProvider $provider,
        SeriesImportProcessLauncher $launcher,
    ): RedirectResponse {
        $validated = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
        ]);

        try {
            $catalog = $provider->inspect($validated['url']);
        } catch (RuntimeException $exception) {
            return back()->withInput()->withErrors(['url' => $exception->getMessage()]);
        }

        $maxSeason = max(array_column($catalog['episodes'], 'season_number'));
        $import = DB::transaction(function () use ($request, $catalog, $maxSeason): SeriesImport {
            $series = Series::query()->where('title', $catalog['title'])->first();
            if ($series === null) {
                $baseSlug = Str::slug($catalog['title']) ?: 'series';
                $slug = $baseSlug;
                $suffix = 2;
                while (Series::query()->where('slug', $slug)->exists()) {
                    $slug = $baseSlug.'-'.$suffix;
                    $suffix++;
                }

                $series = Series::query()->create([
                    'title' => $catalog['title'],
                    'slug' => $slug,
                    'season_count' => $maxSeason,
                    'is_available' => true,
                ]);
            } elseif ($series->season_count < $maxSeason) {
                $series->update(['season_count' => $maxSeason]);
            }

            $existingImport = SeriesImport::query()
                ->where('series_id', $series->id)
                ->where('source_url', $catalog['source_url'])
                ->whereIn('status', ['queued', 'starting', 'running'])
                ->latest('id')
                ->first();
            if ($existingImport !== null) {
                return $existingImport;
            }

            $import = $series->imports()->create([
                'user_id' => $request->user()->id,
                'title' => $catalog['title'],
                'source_url' => $catalog['source_url'],
                'status' => 'queued',
                'phase' => 'Queued',
                'total_episodes' => count($catalog['episodes']),
                'source_metadata' => [
                    'year' => $catalog['year'],
                    'imdb_id' => $catalog['imdb_id'],
                ],
                'idempotency_key' => hash('sha256', $series->id.'|'.$catalog['source_url'].'|'.Str::uuid()),
            ]);

            $import->items()->createMany(array_map(
                static fn (array $episode): array => [
                    'season_number' => $episode['season_number'],
                    'episode_number' => $episode['episode_number'],
                    'title' => $episode['title'],
                    'status' => 'queued',
                ],
                $catalog['episodes'],
            ));

            return $import;
        });

        if ($import->wasRecentlyCreated && $import->status === 'queued' && $import->process_id === null) {
            try {
                $launcher->launch($import);
            } catch (RuntimeException $exception) {
                $import->update([
                    'status' => 'failed',
                    'phase' => 'Failed to start',
                    'error' => $exception->getMessage(),
                ]);
                $import->items()->where('status', 'queued')->update([
                    'status' => 'failed',
                    'phase' => 'Failed to start',
                    'error' => $exception->getMessage(),
                ]);

                return redirect()->route('admin.library.series.create')
                    ->with('error', 'The series import could not start. '.$exception->getMessage());
            }
        }

        return redirect()->route('admin.library.series.create')
            ->with('status', $import->wasRecentlyCreated
                ? 'Series import queued. Progress will update below.'
                : 'This series already has an active import.');
    }

    public function index(SeriesImportProcessInspector $inspector): JsonResponse
    {
        $imports = SeriesImport::query()
            ->with(['series:id,title,slug', 'items' => fn ($query) => $query->orderBy('season_number')->orderBy('episode_number')])
            ->whereIn('status', ['queued', 'starting', 'running', 'finalizing', 'complete', 'partial', 'failed', 'cancelled'])
            ->latest('id')
            ->limit(10)
            ->get();

        $imports->each(function (SeriesImport $import) use ($inspector): void {
            if (! in_array($import->status, ['starting', 'running'], true) || $import->process_id === null) {
                return;
            }

            $processRunning = $inspector->isRunning((int) $import->process_id, (int) $import->getKey());
            if ($processRunning === false) {
                $import->items()->where('status', 'running')->update([
                    'status' => 'failed',
                    'phase' => 'Failed',
                    'error' => 'The import process stopped before this episode finished.',
                ]);
                $completed = $import->items()->whereIn('status', ['complete', 'skipped'])->exists();
                $import->update([
                    'status' => $completed ? 'partial' : 'failed',
                    'phase' => 'Failed',
                    'error' => 'The import process stopped unexpectedly. Retry failed episodes.',
                    'process_id' => null,
                ]);
            }
        });

        return response()->json([
            'imports' => $imports->map(fn (SeriesImport $import): array => [
                'id' => (int) $import->id,
                'title' => $import->title,
                'status' => $import->status,
                'phase' => $import->phase,
                'progress_percent' => (int) $import->progress_percent,
                'completed_episodes' => (int) $import->completed_episodes,
                'total_episodes' => (int) $import->total_episodes,
                'current_season_number' => $import->current_season_number,
                'current_episode_number' => $import->current_episode_number,
                'downloaded_bytes' => (int) $import->downloaded_bytes,
                'total_bytes' => $import->total_bytes,
                'error' => $import->error,
                'can_retry' => in_array($import->status, ['partial', 'failed'], true)
                    && $import->items->contains(fn ($item): bool => $item->status === 'failed'),
                'items' => $import->items->map(fn ($item): array => [
                    'season_number' => (int) $item->season_number,
                    'episode_number' => (int) $item->episode_number,
                    'title' => $item->title,
                    'status' => $item->status,
                    'phase' => $item->phase,
                    'subtitle_status' => $item->subtitle_status,
                    'error' => $item->error,
                ])->values(),
            ])->values(),
        ]);
    }

    public function retry(SeriesImport $seriesImport, SeriesImportProcessLauncher $launcher): RedirectResponse
    {
        if (! in_array($seriesImport->status, ['partial', 'failed'], true)
            || ! $seriesImport->items()->where('status', 'failed')->exists()) {
            return back()->with('error', 'There are no failed episodes to retry.');
        }

        $seriesImport->items()->where('status', 'failed')->update([
            'status' => 'queued',
            'phase' => null,
            'progress_percent' => 0,
            'downloaded_bytes' => 0,
            'total_bytes' => null,
            'error' => null,
        ]);
        $seriesImport->update([
            'status' => 'queued',
            'phase' => 'Queued',
            'progress_percent' => (int) floor($seriesImport->items()->whereIn('status', ['complete', 'skipped'])->count() / max(1, $seriesImport->total_episodes) * 100),
            'error' => null,
            'process_id' => null,
        ]);

        try {
            $launcher->launch($seriesImport->fresh());
        } catch (RuntimeException $exception) {
            $seriesImport->update([
                'status' => 'failed',
                'phase' => 'Failed to start',
                'error' => $exception->getMessage(),
            ]);
            $seriesImport->items()->where('status', 'queued')->update([
                'status' => 'failed',
                'phase' => 'Failed to start',
                'error' => $exception->getMessage(),
            ]);

            return back()->with('error', 'The failed episodes could not be retried. '.$exception->getMessage());
        }

        return back()->with('status', 'Failed episodes queued for retry.');
    }

    public function destroy(SeriesImport $seriesImport): RedirectResponse
    {
        if (! in_array($seriesImport->status, ['queued', 'starting', 'running', 'finalizing'], true)) {
            return back()->with('error', 'This series import is no longer active.');
        }

        $seriesImport->update([
            'status' => 'cancelled',
            'phase' => 'Canceled',
            'error' => null,
        ]);
        $seriesImport->items()->where('status', 'queued')->update(['status' => 'cancelled']);

        return back()->with('status', 'Series import canceled.');
    }
}
