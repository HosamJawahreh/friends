<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Support\BrowserMoviePreparer;
use App\Support\LiveSchemaGuard;
use App\Support\PrivateMediaLibrary;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;

class MoviePreparationController extends Controller
{
    public function store(
        Movie $movie,
        BrowserMoviePreparer $preparer,
        PrivateMediaLibrary $mediaLibrary,
        LiveSchemaGuard $schemaGuard,
    ): RedirectResponse {
        $schemaGuard->ensureMovieStreamColumns();
        $absolutePath = $mediaLibrary->path($movie->disk_path);

        $resolvedAbsolutePath = $absolutePath;

        if ($resolvedAbsolutePath === null) {
            $diskFiles = Storage::disk('local')->files('movies');

            $matchingFile = collect($diskFiles)->first(function (string $path) use ($movie): bool {
                return basename($path) === basename($movie->filename)
                    || basename(pathinfo($path, PATHINFO_FILENAME)) === basename(pathinfo($movie->filename, PATHINFO_FILENAME));
            });

            if (is_string($matchingFile)) {
                $resolvedAbsolutePath = $mediaLibrary->path($matchingFile);

                if ($resolvedAbsolutePath !== null) {
                    $posterPath = pathinfo($matchingFile, PATHINFO_DIRNAME).'/'.
                        pathinfo($matchingFile, PATHINFO_FILENAME).'.poster.webp';

                    $movie->update([
                        'disk_path' => $matchingFile,
                        'poster_path' => Storage::disk('local')->exists($posterPath) ? $posterPath : null,
                    ]);
                }
            }
        }

        $absolutePath = $resolvedAbsolutePath;

        if ($absolutePath === null) {
            return redirect()->route('admin.library.index')
                ->with('status', 'The private movie file is missing.');
        }

        try {
            $preparationError = null;

            try {
                $result = $preparer->prepare($absolutePath);

                if ($result['prepared']) {
                    clearstatcache(true, $absolutePath);
                    $movie->update([
                        'file_size_bytes' => filesize($absolutePath) ?: $movie->file_size_bytes,
                    ]);
                }
            } catch (RuntimeException|ProcessFailedException $exception) {
                $preparationError = $exception->getMessage();
            }

            $published = $preparer->publish($movie, $absolutePath);

            if ($preparationError !== null) {
                return redirect()->route('admin.library.index')
                    ->with('status', $published['message'].' The conversion helper was unavailable, but this H.264/AAC MP4 does not need conversion.');
            }

            return redirect()->route('admin.library.index')
                ->with('status', $published['message']);
        } catch (RuntimeException|ProcessFailedException $exception) {
            return redirect()->route('admin.library.index')
                ->with('status', 'Movie preparation failed: '.$exception->getMessage());
        }
    }
}
