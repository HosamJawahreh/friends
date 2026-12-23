<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MovieImport;
use App\Models\MovieSourceTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MovieImportStatusController extends Controller
{
    private const RETRY_TASK_LOCK_SECONDS = 60;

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
                    'can_start' => $import->source === 'Aflaam' && $import->status === 'failed',
                    'start_warning' => null,
                ];
            })]);
    }

    public function start(Request $request, MovieImport $import): JsonResponse|RedirectResponse
    {
        if ($import->source !== 'Aflaam') {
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
                    'status' => 'starting',
                    'phase' => 'Requesting a fresh Aflaam download',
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

            $metadata = $import->source_metadata ?? [];
            $task = MovieSourceTask::query()->create([
                'task_id' => (string) Str::uuid(),
                'user_id' => $request->user()->getKey(),
                'operation' => 'resolve',
                'status' => 'queued',
                'request_payload' => [
                    'provider' => 'Aflaam',
                    'external_id' => (string) ($metadata['external_id'] ?? ''),
                    'source_url' => $import->source_url,
                    'title' => preg_replace('/\s*\(\d{4}\)$/u', '', $import->title) ?: $import->title,
                    'original_title' => (string) ($metadata['original_title'] ?? $import->title),
                    'year' => isset($metadata['year']) ? (int) $metadata['year'] : null,
                    'description' => $import->description ?? '',
                    'poster_url' => $import->poster_url,
                    'genres' => $metadata['genres'] ?? [],
                    'director' => $metadata['director'] ?? [],
                    'writers' => $metadata['writers'] ?? [],
                    'cast' => $metadata['cast'] ?? [],
                    'imdb_rating' => $metadata['imdb_rating'] ?? null,
                    'original_language' => $metadata['original_language'] ?? null,
                    'subtitle_languages' => $metadata['subtitle_languages'] ?? [],
                    'preferred_quality' => $metadata['selected_quality'] ?? '720p',
                    'idempotency_key' => $import->idempotency_key,
                    'existing_import_id' => $import->getKey(),
                ],
            ]);
            $statusUrl = route('admin.library.movies.source-tasks.show', $task->task_id);
            $successUrl = route('admin.library.movies.create');
            if ($request->expectsJson()) {
                return response()->json(['status' => 'resolving', 'task_id' => $task->task_id], 202);
            }

            return response()->view('admin.library.movie-source-pending', [
                'task' => $task,
                'query' => $import->title,
                'statusUrl' => $statusUrl,
                'searchUrl' => $successUrl,
                'successUrl' => $successUrl,
            ]);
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
