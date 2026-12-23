<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MovieImport;
use App\Support\MovieImportProcessInspector;
use App\Support\MovieImportProcessLauncher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MovieImportStatusController extends Controller
{
    private const RETRY_TASK_LOCK_SECONDS = 60;

    public function index(MovieImportProcessInspector $inspector): JsonResponse
    {
        $this->markExitedProcessesAsFailed($inspector);
        $imports = MovieImport::query()->visibleInRecentDownloads()->latest()->get();
        $activeCount = $imports->whereIn('status', ['starting', 'running', 'publishing'])->count();
        $queuedCount = $imports->where('status', 'queued')->count();

        return response()->json([
            'download_capacity' => [
                'limit' => (int) config('movie_imports.max_concurrent_processes', 4),
                'active' => $activeCount,
                'queued' => $queuedCount,
            ],
            'imports' => $imports->map(function (MovieImport $import): array {

                return [
                    'id' => $import->getKey(),
                    'status' => $import->status,
                    'phase' => $import->phase,
                    'progress_percent' => $import->progress_percent,
                    'downloaded_bytes' => $import->downloaded_bytes,
                    'total_bytes' => $import->total_bytes,
                    'quality' => $import->source_metadata['selected_quality'] ?? null,
                    'error' => $import->error,
                    'movie_url' => $import->movie_id ? route('admin.library.movies.show', $import->movie_id) : null,
                    'can_start' => $import->source === 'QFilm' && $import->status === 'failed',
                    'start_warning' => null,
                ];
            }),
        ]);
    }

    public function start(Request $request, MovieImport $import): JsonResponse|RedirectResponse
    {
        if ($import->source !== 'QFilm') {
            $message = 'This import provider is no longer configured.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 410)
                : redirect()->route('admin.library.movies.create')->withErrors(['import' => $message]);
        }

        $importLock = Cache::lock('movie-import-start:'.$import->getKey(), self::RETRY_TASK_LOCK_SECONDS);
        if (! $importLock->get()) {
            $message = 'This import is already being started.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 409)
                : redirect()->route('admin.library.movies.create')->withErrors(['import' => $message]);
        }

        try {
            $started = MovieImport::query()
                ->whereKey($import->getKey())
                ->where('status', 'failed')
                ->update([
                    'status' => 'queued',
                    'phase' => 'Queued',
                    'progress_percent' => 0,
                    'downloaded_bytes' => 0,
                    'total_bytes' => null,
                    'process_id' => null,
                    'error' => null,
                ]);

            if ($started === 0) {
                $message = 'This import is already starting or can no longer be started.';

                return $request->expectsJson()
                    ? response()->json(['message' => $message], 409)
                    : redirect()->route('admin.library.movies.create')->with('status', $message);
            }

            try {
                app(MovieImportProcessLauncher::class)->launch($import->fresh());
            } catch (\Throwable $exception) {
                Log::error('QFilm import retry process launch failed.', [
                    'import_id' => $import->getKey(),
                    'exception' => $exception::class,
                ]);
                $import->update([
                    'status' => 'failed',
                    'phase' => 'Launch failed',
                    'process_id' => null,
                    'error' => 'The independent QFilm import process could not be started.',
                ]);

                return response()->json(['message' => 'The movie import process could not be started.'], 500);
            }

            return $request->expectsJson()
                ? response()->json(['status' => 'queued', 'import_id' => $import->getKey()], 202)
                : redirect()->route('admin.library.movies.create')->with('status', 'QFilm import queued for retry.');
        } finally {
            $importLock->release();
        }
    }

    public function destroy(MovieImport $import): RedirectResponse
    {
        $removedStatus = DB::transaction(function () use ($import): ?string {
            $currentImport = MovieImport::query()->lockForUpdate()->find($import->getKey());
            if ($currentImport === null || ! in_array($currentImport->status, ['queued', 'starting', 'running', 'failed'], true)) {
                return null;
            }

            $status = $currentImport->status;
            if (in_array($status, ['queued', 'starting', 'running'], true)) {
                $currentImport->update(['status' => 'cancelled', 'phase' => 'Cancelled', 'error' => null]);
            } else {
                $currentImport->delete();
            }

            return $status;
        });

        if ($removedStatus === null) {
            return redirect()->route('admin.library.movies.create')
                ->withErrors(['import' => 'Only queued, running, or failed imports can be removed.']);
        }

        $message = $removedStatus === 'failed' ? 'Failed import removed.' : 'Import cancellation requested.';

        return redirect()->route('admin.library.movies.create')->with('status', $message);
    }

    private function markExitedProcessesAsFailed(MovieImportProcessInspector $inspector): void
    {
        MovieImport::query()->where('source', 'QFilm')->where('status', 'queued')->whereNull('process_id')
            ->where('updated_at', '<=', now()->subMinute())
            ->update([
                'status' => 'failed',
                'phase' => 'Failed',
                'error' => 'The detached QFilm process did not claim this import. Retry it to start a new process.',
            ]);

        MovieImport::query()->where('source', 'QFilm')->whereIn('status', ['starting', 'running', 'publishing'])
            ->whereNotNull('process_id')->get(['id', 'process_id', 'status'])->each(function (MovieImport $import) use ($inspector): void {
                $processRunning = $inspector->isRunning((int) $import->process_id, (int) $import->getKey());
                if ($processRunning !== false) {
                    return;
                }

                MovieImport::query()->whereKey($import->getKey())
                    ->where('status', $import->status)
                    ->where('process_id', $import->process_id)
                    ->update([
                        'status' => 'failed',
                        'phase' => 'Failed',
                        'process_id' => null,
                        'error' => 'The QFilm import process exited unexpectedly. Retry this import.',
                    ]);
            });
    }
}
