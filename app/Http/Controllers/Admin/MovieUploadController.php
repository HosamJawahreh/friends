<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Support\BrowserMoviePreparer;
use App\Support\LiveSchemaGuard;
use App\Support\PosterArtworkGenerator;
use App\Support\PrivateMediaLibrary;
use App\Support\PrivatePosterManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\File as FileRule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class MovieUploadController extends Controller
{
    public function store(
        Request $request,
        PrivatePosterManager $posterManager,
        PosterArtworkGenerator $artworkGenerator,
        BrowserMoviePreparer $browserMoviePreparer,
        PrivateMediaLibrary $mediaLibrary,
        LiveSchemaGuard $schemaGuard,
    ): JsonResponse|RedirectResponse {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],
            'poster' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:10240'],
            'movie' => [
                'required',
                FileRule::types(['mp4'])->max('2048mb'),
                'extensions:mp4',
            ],
        ], [
            'title.required' => 'Enter a movie title.',
            'title.max' => 'Movie titles must be 255 characters or fewer.',
            'description.required' => 'Add a description for this movie.',
            'description.max' => 'Movie descriptions must be 2,000 characters or fewer.',
            'poster.image' => 'Choose a valid image for the movie poster.',
            'poster.mimes' => 'Movie posters must be JPG, PNG, or WebP images.',
            'poster.extensions' => 'Movie posters must use a .jpg, .jpeg, .png, or .webp filename.',
            'poster.max' => 'Movie posters must be 10 MB or smaller.',
            'movie.required' => 'Choose an MP4 movie file to upload.',
            'movie.file' => 'The selected movie could not be read as an uploaded file.',
            'movie.max' => 'Each movie must be 2 GB or smaller.',
            'movie.extensions' => 'Movie filenames must use the .mp4 extension.',
            'movie.mimes' => 'Only valid MP4 video content can be uploaded.',
        ]);

        $file = $data['movie'];
        $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));

        if (mb_strlen($filename) > 255) {
            throw ValidationException::withMessages([
                'movie' => 'The movie filename must be 255 characters or fewer.',
            ]);
        }

        $posterContents = null;

        if (isset($data['poster'])) {
            $uploadedPoster = file_get_contents($data['poster']->getPathname());

            if ($uploadedPoster === false) {
                return response()->json([
                    'message' => 'The uploaded movie poster could not be read.',
                    'errors' => ['poster' => ['The uploaded movie poster could not be read.']],
                ], 422);
            }

            try {
                $posterContents = $artworkGenerator->convertToWebp($uploadedPoster)['contents'];
            } catch (RuntimeException) {
                return response()->json([
                    'message' => 'Choose a supported poster image that is no larger than 40 megapixels.',
                    'errors' => ['poster' => ['Choose a supported poster image that is no larger than 40 megapixels.']],
                ], 422);
            }
        }

        $storedPath = $file->store('movies', 'local');

        if ($storedPath === false) {
            Log::error('Movie upload could not be saved to private storage.', [
                'filename' => $filename,
            ]);

            return response()->json([
                'message' => 'The movie could not be saved to private storage. Check the server storage permissions and try again.',
            ], 500);
        }

        $videoPath = pathinfo($storedPath);
        $posterPath = $videoPath['dirname'].'/'.$videoPath['filename'].'.poster.webp';

        if ($posterContents !== null && ! Storage::disk('local')->put($posterPath, $posterContents)) {
            Storage::disk('local')->delete($storedPath);
            Log::error('Uploaded movie poster could not be saved to private storage.', [
                'filename' => $filename,
            ]);

            return response()->json([
                'message' => 'The movie poster could not be saved to private storage. Check the server storage permissions and try again.',
            ], 500);
        }

        $movie = Movie::query()->create([
            'title' => trim($data['title']),
            'description' => trim($data['description']),
            'filename' => $filename,
            'disk_path' => $storedPath,
            'poster_path' => $posterPath,
            'file_size_bytes' => $file->getSize(),
            'is_available' => true,
        ]);

        $poster = $posterManager->ensure($storedPath, [
            'type' => 'movie',
            'title' => $movie->title,
        ]);

        try {
            $schemaGuard->ensureMovieStreamColumns();
            $absolutePath = $mediaLibrary->path($storedPath);

            if ($absolutePath !== null) {
                $browserMoviePreparer->publish($movie, $absolutePath);
            }
        } catch (RuntimeException $exception) {
            Log::warning('New movie could not be published to a browser-stream mirror.', [
                'movie_id' => $movie->id,
                'filename' => $filename,
                'error' => $exception->getMessage(),
            ]);
        }

        if ($poster['error'] !== null) {
            Log::warning('Movie poster could not be generated after upload.', [
                'movie_id' => $movie->id,
                'filename' => $filename,
                'error' => $poster['error'],
            ]);
        }

        if (! $request->expectsJson()) {
            $statusMessage = $poster['error'] === null
                ? 'Movie uploaded successfully.'
                : 'Movie uploaded successfully, but its poster needs attention: '.$poster['error'];

            return redirect()
                ->route('admin.library.index')
                ->with('status', $statusMessage);
        }

        return response()->json([
            'message' => 'Movie uploaded.',
            'movie' => [
                'id' => $movie->id,
                'title' => $movie->title,
            ],
            'poster_ready' => $poster['path'] !== null,
            'poster_source' => $poster['source'],
            'warning' => $poster['error'],
        ], 201);
    }
}
