<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MovieImportStatusController extends Controller
{
    private const DIRECT_DOWNLOAD_LOCK_SECONDS = 7300;

    public function index(): JsonResponse
    {
        return response()->json(['imports' => MovieImport::query()->visibleInRecentDownloads()->latest()->get()
            ->map(function (MovieImport $import): array {

                return [
                    'id' => $import->getKey(),
                    'status' => $import->status,
                    'phase' => $import->phase,
                    'progress_percent' => $import->progress_percent,
                    'downloaded_bytes' => $import->downloaded_bytes,
                    'error' => $import->error,
                    'movie_url' => $import->movie_id ? route('admin.library.movies.show', $import->movie_id) : null,
                    'can_start' => in_array($import->source, config('movie_imports.providers'), true) && in_array($import->status, ['queued', 'failed'], true),
                    'start_warning' => null,
                ];
            })]);
    }

    public function start(Request $request, MovieImport $import): JsonResponse|RedirectResponse
    {
        if (! in_array($import->source, config('movie_imports.providers'), true)) {
            $message = 'This import provider is no longer configured.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 410)
                : redirect()->route('admin.library.movies.create')->withErrors(['import' => $message]);
        }

        $importLock = Cache::lock('movie-import-start:'.$import->getKey(), self::DIRECT_DOWNLOAD_LOCK_SECONDS);
        if (! $importLock->get()) {
            $message = 'This import is already being started.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 409)
                : redirect()->route('admin.library.movies.create')->withErrors(['import' => $message]);
        }

        try {
            $started = MovieImport::query()
                ->whereKey($import->getKey())
                ->where(function (Builder $query): void {
                    $query->whereIn('status', ['queued', 'failed'])
                        ->orWhere(function (Builder $query): void {
                            $query->where('status', 'starting')
                                ->where('updated_at', '<=', now()->subMinutes(2));
                        });
                })
                ->update([
                    'status' => 'starting',
                    'phase' => 'Starting direct download',
                    'progress_percent' => 0,
                    'downloaded_bytes' => 0,
                    'error' => null,
                ]);

            if ($started === 0) {
                $message = 'This import is already starting or can no longer be started.';

                return $request->expectsJson()
                    ? response()->json(['message' => $message], 409)
                    : redirect()->route('admin.library.movies.create')->with('status', $message);
            }

            set_time_limit(0);
            ignore_user_abort(true);
            $importId = $import->getKey();
            ImportMovie::dispatchSync($importId, true);
            $completedImport = MovieImport::query()->find($importId);
            if ($completedImport === null) {
                $message = 'Import was cancelled and removed.';

                return $request->expectsJson()
                    ? response()->json(['status' => 'cancelled', 'message' => $message])
                    : redirect()->route('admin.library.movies.create')->with('status', $message);
            }

            $message = $completedImport->status === 'complete'
                ? 'Movie downloaded and added to your library.'
                : 'Download finished. Check the import details below.';

            return $request->expectsJson()
                ? response()->json([
                    'status' => $completedImport->status,
                    'phase' => $completedImport->phase,
                    'progress_percent' => $completedImport->progress_percent,
                    'error' => $completedImport->error,
                    'message' => $message,
                ])
                : redirect()->route('admin.library.movies.create')->with('status', $message);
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
            $currentImport->delete();

            return $status;
        });

        if ($removedStatus === null) {
            return redirect()->route('admin.library.movies.create')
                ->withErrors(['import' => 'Only queued, running, or failed imports can be removed.']);
        }

        $message = $removedStatus === 'failed' ? 'Failed import removed.' : 'Import cancelled and removed.';

        return redirect()->route('admin.library.movies.create')->with('status', $message);
    }
}
