<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Support\PosterArtworkGenerator;
use App\Support\PrivatePosterManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use RuntimeException;

class MovieAdminController extends Controller
{
    public function show(Movie $movie): View
    {
        abort_unless($movie->is_available, 404);

        return view('admin.movies.show', [
            'movie' => $movie,
            'streamUrl' => $movie->public_stream_path
                ? asset($movie->public_stream_path)
                : route('movies.stream', $movie),
        ]);
    }

    public function edit(Movie $movie): View
    {
        return view('admin.movies.edit', [
            'movie' => $movie,
        ]);
    }

    public function update(
        Request $request,
        Movie $movie,
        PosterArtworkGenerator $artworkGenerator,
    ): RedirectResponse {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],
            'poster' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $movie->update([
            'title' => trim($data['title']),
            'description' => trim($data['description']),
        ]);

        if (isset($data['poster'])) {
            $contents = file_get_contents($data['poster']->getPathname());

            if ($contents === false) {
                return back()->withErrors(['poster' => 'The poster could not be read.']);
            }

            try {
                $posterContents = $artworkGenerator->convertToWebp($contents)['contents'];
            } catch (RuntimeException $exception) {
                return back()->withErrors(['poster' => $exception->getMessage()]);
            }

            $posterPath = $movie->poster_path;

            if (! is_string($posterPath) || $posterPath === '') {
                $videoPath = pathinfo($movie->disk_path);
                $posterPath = $videoPath['dirname'].'/'.$videoPath['filename'].'.poster.webp';
            }

            if (! Storage::disk('local')->put($posterPath, $posterContents)) {
                return back()->withErrors(['poster' => 'The poster could not be saved.']);
            }

            $movie->update(['poster_path' => $posterPath]);
        }

        return redirect()->route('admin.library.movies.show', $movie)
            ->with('status', 'Movie updated.');
    }

    public function generatePoster(Movie $movie, PrivatePosterManager $posterManager): RedirectResponse
    {
        $result = $posterManager->ensure($movie->disk_path, [
            'type' => 'movie',
            'title' => $movie->title,
        ], true);

        if ($result['path'] !== null) {
            $movie->update(['poster_path' => $result['path']]);

            return redirect()->route('admin.library.movies.show', $movie)
                ->with('status', 'Movie poster generated successfully.');
        }

        return redirect()->route('admin.library.movies.show', $movie)
            ->withErrors(['poster' => $result['error'] ?? 'The movie poster could not be generated.']);
    }

    public function destroy(Movie $movie): RedirectResponse
    {
        if (is_string($movie->public_stream_path) && $movie->public_stream_path !== '') {
            $mirrorDirectory = public_path(dirname($movie->public_stream_path));

            if (is_dir($mirrorDirectory)) {
                File::deleteDirectory($mirrorDirectory);
            }
        }

        Storage::disk('local')->delete(array_filter([
            $movie->disk_path,
            $movie->poster_path,
        ], fn ($path): bool => is_string($path) && $path !== ''));

        $movie->delete();

        return redirect()->route('admin.library.index')
            ->with('status', 'Movie deleted.');
    }
}
