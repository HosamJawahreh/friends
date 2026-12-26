<?php

namespace App\Http\Controllers;

use App\Models\Movie;
use App\Models\Series;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FavoriteController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        return view('favorites.index', [
            'movies' => $user->favoriteMovies()
                ->where('movies.is_available', true)
                ->orderByPivot('created_at', 'desc')
                ->get(['movies.id', 'movies.title', 'movies.poster_path']),
            'series' => $user->favoriteSeries()
                ->where('series.is_available', true)
                ->orderByPivot('created_at', 'desc')
                ->get(['series.id', 'series.title', 'series.slug', 'series.poster_path']),
        ]);
    }

    public function storeMovie(Request $request, Movie $movie): JsonResponse|RedirectResponse
    {
        abort_unless($movie->is_available, 404);

        $request->user()->favoriteMovies()->syncWithoutDetaching([$movie->getKey()]);

        return $this->respond($request, true, 'Added to favorites.');
    }

    public function destroyMovie(Request $request, Movie $movie): JsonResponse|RedirectResponse
    {
        $request->user()->favoriteMovies()->detach($movie->getKey());

        return $this->respond($request, false, 'Removed from favorites.');
    }

    public function storeSeries(Request $request, Series $series): JsonResponse|RedirectResponse
    {
        abort_unless($series->is_available, 404);

        $request->user()->favoriteSeries()->syncWithoutDetaching([$series->getKey()]);

        return $this->respond($request, true, 'Added to favorites.');
    }

    public function destroySeries(Request $request, Series $series): JsonResponse|RedirectResponse
    {
        $request->user()->favoriteSeries()->detach($series->getKey());

        return $this->respond($request, false, 'Removed from favorites.');
    }

    private function respond(Request $request, bool $favorited, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'favorited' => $favorited,
                'message' => $message,
            ]);
        }

        return back()->with('status', $message);
    }
}
