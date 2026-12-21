<?php

namespace App\Http\Controllers;

use App\Models\Series;
use App\Support\PrivateMediaLibrary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SeriesController extends Controller
{
    public function show(Series $series): View|RedirectResponse
    {
        abort_unless($series->is_available, 404);

        if ($series->slug === 'friends') {
            return redirect()->route('home');
        }

        $seasonCounts = $this->availableSeasonCounts($series);

        return view('series.show', [
            'series' => $series,
            'seasonCounts' => $seasonCounts,
            'totalEpisodes' => $seasonCounts->sum(),
        ]);
    }

    public function season(Request $request, Series $series, int $season): View
    {
        abort_unless($series->is_available && $season >= 1 && $season <= 99, 404);

        $seasonCounts = $this->availableSeasonCounts($series);
        abort_unless($seasonCounts->has($season), 404);

        $search = trim((string) $request->query('q', ''));
        $episodes = $series->episodes()
            ->where('is_available', true)
            ->where('season_number', $season)
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('filename', 'like', "%{$search}%");
                });
            })
            ->select(['id', 'season_number', 'episode_number', 'title'])
            ->with(['watchProgress' => fn ($query) => $query->where('user_id', $request->user()->id)])
            ->orderBy('episode_number')
            ->get();

        return view('series.season', [
            'series' => $series,
            'episodes' => $episodes,
            'season' => $season,
            'totalEpisodes' => $seasonCounts->get($season),
            'seasonCounts' => $seasonCounts,
            'search' => $search,
        ]);
    }

    public function poster(Series $series, PrivateMediaLibrary $mediaLibrary): BinaryFileResponse|RedirectResponse
    {
        abort_unless($series->is_available, 404);

        $posterPath = $series->poster_path === null
            ? null
            : $mediaLibrary->path($series->poster_path);

        if (! $this->isReadablePoster($posterPath)) {
            $posterPath = null;

            if ($series->slug === 'friends') {
                return redirect(asset('images/seasons/season-01.jpg'));
            }

            $firstEpisode = $series->episodes()
                ->where('is_available', true)
                ->orderBy('season_number')
                ->orderBy('episode_number')
                ->first();

            if ($firstEpisode !== null) {
                $videoPath = pathinfo($firstEpisode->disk_path);
                $episodePosterPath = $mediaLibrary->path(
                    $videoPath['dirname'].'/'.$videoPath['filename'].'.poster.webp',
                );

                if ($this->isReadablePoster($episodePosterPath)) {
                    $posterPath = $episodePosterPath;
                }
            }

            if ($posterPath === null) {
                return redirect(asset('images/backgrounds/cinematic-movie-placeholder.webp'));
            }
        }

        return response()->file($posterPath, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }

    private function isReadablePoster(?string $path): bool
    {
        return $path !== null
            && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true)
            && is_file($path)
            && is_readable($path);
    }

    /**
     * @return Collection<int, int>
     */
    private function availableSeasonCounts(Series $series): Collection
    {
        return $series->episodes()
            ->where('is_available', true)
            ->selectRaw('season_number, count(*) as episode_count')
            ->groupBy('season_number')
            ->orderBy('season_number')
            ->pluck('episode_count', 'season_number');
    }
}
