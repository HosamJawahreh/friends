<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MovieImport;
use Illuminate\Http\JsonResponse;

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
            ])]);
    }
}
