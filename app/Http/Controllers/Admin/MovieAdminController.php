<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Models\MovieImport;
use App\Support\FilmohubPosterDownloader;
use App\Support\MovieSubtitleRetryService;
use App\Support\OfficialMovieMetadataResolver;
use App\Support\PosterArtworkGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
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
            'streamUrl' => route('movies.stream', $movie),
        ]);
    }

    public function edit(Movie $movie): View
    {
        return view('admin.movies.edit', [
            'movie' => $movie,
        ]);
    }

    public function retrySubtitles(Movie $movie, MovieSubtitleRetryService $subtitleRetry): RedirectResponse
    {
        abort_unless($movie->is_available, 404);

        $result = $subtitleRetry->retry($movie, true);

        return match ($result) {
            'attached' => back()->with('status', 'Arabic subtitles added to the movie.'),
            'already_attached' => back()->with('status', 'Arabic subtitles are already attached to this movie.'),
            'no_match' => back()->withErrors(['subtitle' => 'No Arabic subtitle matched this movie on SubSource or SubDL.']),
            'not_configured' => back()->withErrors(['subtitle' => 'SubSource and SubDL are not configured for subtitle searches.']),
            'media_unavailable' => back()->withErrors(['subtitle' => 'The movie file is missing from private storage, so subtitle search could not run.']),
            'providers_unavailable' => back()->withErrors(['subtitle' => 'Subtitle providers are temporarily unavailable. The movie file is unchanged; please retry later.']),
            default => back()->withErrors(['subtitle' => 'The subtitle retry failed. Check application logs.']),
        };
    }

    public function refreshMetadata(
        Movie $movie,
        OfficialMovieMetadataResolver $metadataResolver,
        FilmohubPosterDownloader $posterDownloader,
    ): RedirectResponse {
        $year = $movie->source_metadata['year'] ?? null;
        if (! is_numeric($year) || (int) $year < 1888) {
            preg_match('/(?<!\d)((?:19|20)\d{2})(?!\d)/', $movie->title, $yearMatch);
            $year = $yearMatch[1] ?? null;
        }
        if (! is_numeric($year) || (int) $year < 1888) {
            return back()->withErrors(['metadata' => 'A release year is required to find official movie metadata.']);
        }

        try {
            $metadata = $metadataResolver->resolve($movie->title, (int) $year);
        } catch (RuntimeException $exception) {
            Log::notice('Official movie metadata refresh failed.', [
                'movie_id' => $movie->getKey(),
                'reason' => $exception->getMessage(),
            ]);

            return back()->withErrors(['metadata' => 'Official movie metadata could not be reached. Try again later.']);
        }

        if ($metadata === null) {
            return back()->withErrors(['metadata' => 'No exact official movie title and year match was found.']);
        }

        $posterUrl = $metadata['poster_url'] ?? null;
        if (! is_string($posterUrl)) {
            return back()->withErrors(['metadata' => 'Official movie metadata does not include a poster.']);
        }

        try {
            $posterContents = $posterDownloader->download($posterUrl);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['metadata' => $exception->getMessage()]);
        }

        $posterPath = $movie->poster_path;
        if (! is_string($posterPath) || $posterPath === '') {
            $videoPath = pathinfo($movie->disk_path);
            $posterPath = $videoPath['dirname'].'/'.$videoPath['filename'].'.poster.webp';
        }
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($posterPath));
        if (! $disk->put($posterPath, $posterContents)) {
            return back()->withErrors(['metadata' => 'The official movie poster could not be saved to private storage.']);
        }

        $sourceMetadata = $movie->source_metadata ?? [];
        $sourceMetadata['year'] = (int) $year;
        $sourceMetadata['tmdb_id'] = $metadata['tmdb_id'];
        $sourceMetadata['poster_url'] = $posterUrl;
        $sourceMetadata['metadata_sources'] = array_values(array_unique([
            ...(is_array($sourceMetadata['metadata_sources'] ?? null) ? $sourceMetadata['metadata_sources'] : []),
            'TMDb',
        ]));
        $sourceMetadata['metadata_field_sources'] = [
            ...(is_array($sourceMetadata['metadata_field_sources'] ?? null) ? $sourceMetadata['metadata_field_sources'] : []),
            'description' => 'TMDb',
            'poster' => 'TMDb',
        ];
        $movie->update([
            'description' => $metadata['description'],
            'poster_path' => $posterPath,
            'source_metadata' => $sourceMetadata,
        ]);

        return redirect()->route('admin.library.movies.edit', $movie)
            ->with('status', 'Official movie metadata and poster refreshed.');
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

    public function destroy(Movie $movie): RedirectResponse
    {
        $movieId = $movie->getKey();
        $mirrorDirectory = null;

        if (is_string($movie->public_stream_path) && $movie->public_stream_path !== '') {
            $mirrorDirectory = public_path(dirname($movie->public_stream_path));
        }

        DB::transaction(function () use ($movie): void {
            MovieImport::query()->where('movie_id', $movie->getKey())->delete();
            $movie->delete();
        });

        if ($mirrorDirectory !== null && is_dir($mirrorDirectory) && ! File::deleteDirectory($mirrorDirectory)) {
            Log::error('Movie was removed from the library, but its public stream copy could not be deleted.', [
                'movie_id' => $movieId,
                'directory' => $mirrorDirectory,
            ]);

            return redirect()->route('admin.library.index')
                ->withErrors(['movie' => 'Movie removed from the library, but its public stream copy could not be deleted. Check application logs.']);
        }

        return redirect()->route('admin.library.index')
            ->with('status', 'Movie removed from the library. Private media files were kept.');
    }
}
