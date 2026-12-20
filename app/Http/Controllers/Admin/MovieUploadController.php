<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Movie;
use App\Support\PrivatePosterManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\File as FileRule;
use Illuminate\View\View;

class MovieUploadController extends Controller
{
    public function index(): View
    {
        return view('admin.movies.index', [
            'movies' => Movie::query()
                ->where('is_available', true)
                ->orderByDesc('created_at')
                ->paginate(24),
        ]);
    }

    public function store(Request $request, PrivatePosterManager $posterManager): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],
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
            'movie.required' => 'Choose an MP4 movie file to upload.',
            'movie.file' => 'The selected movie could not be read as an uploaded file.',
            'movie.max' => 'Each movie must be 2 GB or smaller.',
            'movie.extensions' => 'Movie filenames must use the .mp4 extension.',
            'movie.mimes' => 'Only valid MP4 video content can be uploaded.',
        ]);

        $file = $data['movie'];
        $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));

        if (mb_strlen($filename) > 255) {
            return response()->json([
                'message' => 'The movie filename must be 255 characters or fewer.',
            ], 422);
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

        if ($poster['error'] !== null) {
            Log::warning('Movie poster could not be generated after upload.', [
                'movie_id' => $movie->id,
                'filename' => $filename,
                'error' => $poster['error'],
            ]);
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
