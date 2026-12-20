<?php

namespace App\Http\Controllers;

use App\Models\Movie;
use App\Support\PrivateMediaLibrary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MovieController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim($request->string('q')->toString());

        $movies = Movie::query()
            ->where('is_available', true)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('filename', 'like', "%{$search}%");
                });
            })
            ->with(['watchProgress' => fn (HasMany $query) => $query->where('user_id', $request->user()->id)])
            ->orderBy('title')
            ->paginate(24)
            ->withQueryString();

        return view('movies.index', [
            'movies' => $movies,
            'search' => $search,
        ]);
    }

    public function show(Request $request, Movie $movie): View
    {
        abort_unless($movie->is_available, 404);

        $progress = $request->user()->movieWatchProgress()
            ->where('movie_id', $movie->id)
            ->first();

        return view('movies.show', [
            'movie' => $movie,
            'progress' => $progress,
        ]);
    }

    public function poster(Movie $movie, PrivateMediaLibrary $mediaLibrary): BinaryFileResponse|RedirectResponse
    {
        abort_unless($movie->is_available, 404);

        $posterRelativePath = $movie->poster_path;

        if ($posterRelativePath === null || strtolower(pathinfo($posterRelativePath, PATHINFO_EXTENSION)) !== 'webp') {
            $videoPath = pathinfo($movie->disk_path);
            $posterRelativePath = $videoPath['dirname'].'/'.$videoPath['filename'].'.poster.webp';
        }

        $posterPath = $mediaLibrary->path($posterRelativePath);

        if ($posterPath === null || ! is_file($posterPath) || ! is_readable($posterPath)) {
            return redirect(asset('images/backgrounds/player-poster.webp'));
        }

        return response()->file($posterPath, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }

    public function stream(Request $request, Movie $movie, PrivateMediaLibrary $mediaLibrary): StreamedResponse
    {
        abort_unless($movie->is_available, 404);

        return $mediaLibrary->stream($movie->disk_path, $request->header('Range'));
    }
}
