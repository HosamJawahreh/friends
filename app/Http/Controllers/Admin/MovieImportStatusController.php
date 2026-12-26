<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MovieImport;
use App\Support\MovieImportProcessInspector;
use App\Support\MovieImportProcessLauncher;
use App\Support\MovieSourceRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MovieImportStatusController extends Controller
{
    private const RETRY_TASK_LOCK_SECONDS = 60;

    public function index(Request $request, MovieImportProcessInspector $inspector, MovieSourceRegistry $sources): JsonResponse
    {
        $this->markExitedProcessesAsFailed($inspector, $sources);
        $imports = MovieImport::query()->visibleInRecentDownloads()
            ->when(! $request->user()->is_admin, fn ($query) => $query->where('user_id', $request->user()->id))
            ->latest()
            ->get();
        $activeCount = $imports->whereIn('status', ['starting', 'running', 'publishing'])->count();
        $queuedCount = $imports->where('status', 'queued')->count();

        $response = response()->json([
            'download_capacity' => [
                'limit' => (int) config('movie_imports.max_concurrent_processes', 4),
                'active' => $activeCount,
                'queued' => $queuedCount,
            ],
            'imports' => $imports->map(function (MovieImport $import) use ($request, $sources): array {

                return [
                    'id' => $import->getKey(),
                    'title' => $import->title,
                    'remove_url' => route('admin.library.movies.imports.destroy', $import),
                    'can_auto_remove' => $import->user_id === $request->user()->getKey(),
                    'status' => $import->status,
                    'phase' => $import->phase,
                    'progress_percent' => $import->progress_percent,
                    'downloaded_bytes' => $import->downloaded_bytes,
                    'total_bytes' => $import->total_bytes,
                    'quality' => $import->source_metadata['selected_quality'] ?? null,
                    'error' => $import->error,
                    'movie_url' => $import->movie_id ? route('admin.library.movies.show', $import->movie_id) : null,
                    'can_start' => $sources->supports($import->source) && $import->status === 'failed',
                    'start_warning' => null,
                ];
            }),
        ]);

        return $response
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    public function start(Request $request, MovieImport $import, MovieSourceRegistry $sources): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->is_admin || $import->user_id === $request->user()->id, 404);

        if (! $sources->supports($import->source)) {
            $message = 'This import source is no longer configured.';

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
                Log::error('Movie import retry process launch failed.', [
                    'import_id' => $import->getKey(),
                    'provider' => $import->source,
                    'exception' => $exception::class,
                ]);
                $import->update([
                    'status' => 'failed',
                    'phase' => 'Launch failed',
                    'process_id' => null,
                    'error' => 'The independent movie import process could not be started.',
                ]);

                return response()->json(['message' => 'The movie import process could not be started.'], 500);
            }

            return $request->expectsJson()
                ? response()->json(['status' => 'queued', 'import_id' => $import->getKey()], 202)
                : redirect()->route('admin.library.movies.create')->with('status', 'Movie import queued for retry.');
        } finally {
            $importLock->release();
        }
    }

    public function destroy(Request $request, MovieImport $import): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->is_admin || $import->user_id === $request->user()->id, 404);

        $removedStatus = DB::transaction(function () use ($import): ?string {
            $currentImport = MovieImport::query()->lockForUpdate()->find($import->getKey());
            if ($currentImport === null || ! in_array($currentImport->status, ['queued', 'starting', 'running', 'failed', 'cancelled'], true)) {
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
            $message = 'Only queued, running, failed, or cancelled imports can be removed.';

            if ($request->expectsJson()) {
                return response()->json(['removed' => false, 'message' => $message], 409);
            }

            return redirect()->route('admin.library.movies.create')
                ->withErrors(['import' => $message]);
        }

        $removed = in_array($removedStatus, ['failed', 'cancelled'], true);
        $message = match ($removedStatus) {
            'failed' => 'Failed import removed.',
            'cancelled' => 'Cancelled import removed.',
            default => 'Import cancellation requested.',
        };

        if ($request->expectsJson()) {
            return response()->json([
                'removed' => $removed,
                'status' => $removed ? 'removed' : 'cancelled',
            ], $removed ? 200 : 202);
        }

        return redirect()->route('admin.library.movies.create')->with('status', $message);
    }

    private function markExitedProcessesAsFailed(MovieImportProcessInspector $inspector, MovieSourceRegistry $sources): void
    {
        $providerIds = $sources->providerIds();
        MovieImport::query()->whereIn('source', $providerIds)->where('status', 'queued')->whereNull('process_id')
            ->where('updated_at', '<=', now()->subMinute())
            ->update([
                'status' => 'failed',
                'phase' => 'Failed',
                'error' => 'The detached movie import process did not claim this import. Retry it to start a new process.',
            ]);

        MovieImport::query()->whereIn('source', $providerIds)->whereIn('status', ['starting', 'running', 'publishing'])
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
                        'error' => 'The movie import process exited unexpectedly. Retry this import.',
                    ]);
            });
    }
}
