<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Support\BrowserMoviePreparer;
use App\Support\PrivateMediaLibrary;
use Illuminate\Http\RedirectResponse;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;

class MoviePreparationController extends Controller
{
    public function store(
        Movie $movie,
        BrowserMoviePreparer $preparer,
        PrivateMediaLibrary $mediaLibrary,
    ): RedirectResponse {
        $absolutePath = $mediaLibrary->path($movie->disk_path);

        if ($absolutePath === null) {
            return redirect()->route('admin.library.index')
                ->with('status', 'The private movie file is missing.');
        }

        try {
            $result = $preparer->prepare($absolutePath);

            if ($result['prepared']) {
                clearstatcache(true, $absolutePath);
                $movie->update([
                    'file_size_bytes' => filesize($absolutePath) ?: $movie->file_size_bytes,
                ]);
            }

            $published = $preparer->publish($movie, $absolutePath);

            return redirect()->route('admin.library.index')
                ->with('status', $published['message']);
        } catch (RuntimeException|ProcessFailedException $exception) {
            return redirect()->route('admin.library.index')
                ->with('status', 'Movie preparation failed: '.$exception->getMessage());
        }
    }
}
