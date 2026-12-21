<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\MovieLibraryWriter;
use App\Support\PosterArtworkGenerator;
use App\Support\ResumableMovieUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\File as FileRule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class MovieUploadSessionController extends Controller
{
    public function store(
        Request $request,
        ResumableMovieUpload $uploads,
        PosterArtworkGenerator $artworkGenerator,
    ): JsonResponse {
        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],
            'filename' => ['required', 'string', 'max:255'],
            'file_size_bytes' => ['required', 'integer', 'min:1', 'max:2147483648'],
            'file_last_modified' => ['nullable', 'integer', 'min:0'],
            'poster' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'upload_id.required' => 'The movie upload identifier is required.',
            'upload_id.uuid' => 'The movie upload identifier is invalid.',
            'title.required' => 'Enter a movie title.',
            'title.max' => 'Movie titles must be 255 characters or fewer.',
            'description.required' => 'Add a description for this movie.',
            'description.max' => 'Movie descriptions must be 2,000 characters or fewer.',
            'filename.required' => 'Choose an MP4 movie file.',
            'filename.max' => 'The movie filename must be 255 characters or fewer.',
            'file_size_bytes.required' => 'The movie file size is required.',
            'file_size_bytes.max' => 'Each movie must be 2 GB or smaller.',
            'poster.image' => 'Choose a valid image for the movie poster.',
            'poster.mimes' => 'Movie posters must be JPG, PNG, or WebP images.',
            'poster.extensions' => 'Movie posters must use a .jpg, .jpeg, .png, or .webp filename.',
            'poster.max' => 'Movie posters must be 10 MB or smaller.',
        ]);

        $filename = basename(str_replace('\\', '/', $data['filename']));

        if (mb_strlen($filename) > 255) {
            throw ValidationException::withMessages([
                'filename' => 'The movie filename must be 255 characters or fewer.',
            ]);
        }

        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'mp4') {
            throw ValidationException::withMessages([
                'filename' => 'Movie filenames must use the .mp4 extension.',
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
                $posterContents = $artworkGenerator->convertToPortraitWebp($uploadedPoster, 1280, 720)['contents'];
            } catch (RuntimeException) {
                return response()->json([
                    'message' => 'Choose a supported poster image that is no larger than 40 megapixels.',
                    'errors' => ['poster' => ['Choose a supported poster image that is no larger than 40 megapixels.']],
                ], 422);
            }
        }

        try {
            $status = $uploads->begin(
                (int) $request->user()->getAuthIdentifier(),
                $data['upload_id'],
                [
                    'title' => trim($data['title']),
                    'description' => trim($data['description']),
                    'filename' => $filename,
                    'file_size_bytes' => (int) $data['file_size_bytes'],
                    'file_last_modified' => (int) ($data['file_last_modified'] ?? 0),
                ],
                $posterContents,
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json($status);
    }

    public function show(Request $request, string $uploadId, ResumableMovieUpload $uploads): JsonResponse
    {
        $status = $uploads->status((int) $request->user()->getAuthIdentifier(), $uploadId);

        if ($status === null) {
            return response()->json(['message' => 'The movie upload session was not found or has expired.'], 404);
        }

        return response()->json($status);
    }

    public function update(
        Request $request,
        string $uploadId,
        ResumableMovieUpload $uploads,
    ): JsonResponse {
        $data = $request->validate([
            'chunk' => ['required', 'file', 'max:4096'],
        ], [
            'chunk.required' => 'Choose the next movie chunk to upload.',
            'chunk.file' => 'The movie chunk could not be read.',
            'chunk.max' => 'Movie chunks must be 8 MB or smaller.',
        ]);

        $contentRange = $request->header('Content-Range');

        if (! is_string($contentRange) || ! preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/', $contentRange, $range)) {
            return response()->json(['message' => 'A valid Content-Range header is required.'], 422);
        }

        try {
            $result = $uploads->append(
                (int) $request->user()->getAuthIdentifier(),
                $uploadId,
                $data['chunk'],
                (int) $range[1],
                (int) $range[2],
                (int) $range[3],
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        if (! $result['accepted']) {
            return response()->json([
                'message' => 'The server has a different upload offset. Resume from the returned offset.',
                'offset' => $result['offset'],
            ], 409);
        }

        return response()->json(['offset' => $result['offset']]);
    }

    public function complete(
        Request $request,
        string $uploadId,
        ResumableMovieUpload $uploads,
        MovieLibraryWriter $movieWriter,
    ): JsonResponse {
        $userId = (int) $request->user()->getAuthIdentifier();
        $status = $uploads->status($userId, $uploadId);

        if ($status === null) {
            return response()->json(['message' => 'The movie upload session was not found or has expired.'], 404);
        }

        if ($status['status'] === 'complete') {
            if (! is_array($status['result'])) {
                throw new RuntimeException('The completed movie upload has no stored result.');
            }

            return response()->json($status['result']);
        }

        if ($status['offset'] !== $status['file_size_bytes']) {
            return response()->json([
                'message' => 'The movie upload is incomplete.',
                'offset' => $status['offset'],
            ], 409);
        }

        $disk = Storage::disk('local');
        $stagedPath = $uploads->stagedFilePath($userId, $uploadId);
        $expectedSize = (int) $status['file_size_bytes'];
        $targetPath = "movies/{$userId}/{$uploadId}.mp4";
        $sourcePath = $disk->exists($stagedPath) ? $stagedPath : $targetPath;
        $sourceAbsolutePath = $disk->path($sourcePath);

        if (! is_file($sourceAbsolutePath) || ! is_readable($sourceAbsolutePath)) {
            return response()->json(['message' => 'The uploaded movie could not be read from private storage.'], 500);
        }

        $movieFile = new UploadedFile(
            $sourceAbsolutePath,
            $status['filename'],
            null,
            UPLOAD_ERR_OK,
            true,
        );
        $fileValidation = Validator::make(['movie' => $movieFile], [
            'movie' => ['required', FileRule::types(['mp4'])->max('2048mb'), 'extensions:mp4'],
        ], [
            'movie.max' => 'Each movie must be 2 GB or smaller.',
            'movie.extensions' => 'Movie filenames must use the .mp4 extension.',
            'movie.mimes' => 'Only valid MP4 video content can be uploaded.',
        ]);

        if ($fileValidation->fails()) {
            return response()->json([
                'message' => 'The uploaded file is not a valid MP4 movie.',
                'errors' => $fileValidation->errors(),
            ], 422);
        }

        $posterPath = "movies/{$userId}/{$uploadId}.poster.webp";
        $stagedPosterPath = $uploads->stagedPosterPath($userId, $uploadId);
        $disk->makeDirectory(dirname($targetPath));

        if (
            $disk->exists($stagedPosterPath)
            && ! $disk->exists($posterPath)
            && ! $disk->move($stagedPosterPath, $posterPath)
        ) {
            Log::error('Uploaded movie poster could not be moved to its private library location.', [
                'upload_id' => $uploadId,
            ]);

            return response()->json(['message' => 'The movie poster could not be saved to private storage.'], 500);
        }

        if (! $disk->exists($targetPath) && ! $disk->move($stagedPath, $targetPath)) {
            Log::error('Uploaded movie could not be moved to its private library location.', [
                'upload_id' => $uploadId,
            ]);

            return response()->json(['message' => 'The movie could not be saved to private storage.'], 500);
        }

        if ($disk->size($targetPath) !== $expectedSize) {
            return response()->json(['message' => 'The saved movie size does not match the completed upload.'], 409);
        }

        $storedMovie = $movieWriter->store(
            $targetPath,
            $status['filename'],
            $expectedSize,
            $status['title'],
            $status['description'],
            $posterPath,
            $uploadId,
        );

        $movieId = (int) $storedMovie['movie']->getKey();
        $movieTitle = (string) $storedMovie['movie']->getAttribute('title');
        $response = [
            'message' => 'Movie uploaded.',
            'movie' => [
                'id' => $movieId,
                'title' => $movieTitle,
            ],
            'poster_ready' => $storedMovie['poster']['path'] !== null,
            'poster_source' => $storedMovie['poster']['source'],
            'warning' => $storedMovie['poster']['error'],
        ];

        if (! $uploads->markComplete($userId, $uploadId, $response)) {
            Log::error('Uploaded movie was saved but its resumable session could not be marked complete.', [
                'upload_id' => $uploadId,
                'movie_id' => $movieId,
            ]);

            return response()->json([
                'message' => 'The movie was saved, but upload completion could not be confirmed. Retry completion safely.',
            ], 500);
        }

        return response()->json($response, 201);
    }

    public function destroy(Request $request, string $uploadId, ResumableMovieUpload $uploads): JsonResponse
    {
        $userId = (int) $request->user()->getAuthIdentifier();
        $status = $uploads->status($userId, $uploadId);

        if ($status === null) {
            return response()->json(['message' => 'The movie upload session was not found or has expired.'], 404);
        }

        if ($status['status'] === 'complete') {
            return response()->json(['message' => 'A completed movie upload cannot be canceled.'], 409);
        }

        if (! $uploads->cancel($userId, $uploadId)) {
            return response()->json(['message' => 'The movie upload session could not be canceled.'], 500);
        }

        return response()->json(['message' => 'Movie upload canceled.']);
    }
}
