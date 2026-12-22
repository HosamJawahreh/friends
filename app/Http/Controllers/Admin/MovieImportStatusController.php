<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ImportMovie;
use App\Models\MovieImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

class MovieImportStatusController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['imports' => MovieImport::query()->latest()->limit(10)->get()
            ->map(fn (MovieImport $import): array => [
                'id' => $import->getKey(),
                'status' => $import->status,
                'phase' => $import->phase,
                'progress_percent' => $import->progress_percent,
                'downloaded_bytes' => $import->downloaded_bytes,
                'error' => $import->error,
                'movie_url' => $import->movie_id ? route('admin.library.movies.show', $import->movie_id) : null,
                'worker_warning' => $import->status === 'queued' && $import->created_at->lt(now()->subMinutes(2))
                    ? 'Import worker has not started. Start it below or check the server scheduler.' : null,
            ])]);
    }

    public function start(MovieImport $import): RedirectResponse
    {
        if ($import->status === 'queued') {
            ImportMovie::dispatch($import->getKey())->onConnection('background');
        }

        return redirect()->route('admin.library.movies.create')->with('status', 'Import worker start requested.');
    }
}
