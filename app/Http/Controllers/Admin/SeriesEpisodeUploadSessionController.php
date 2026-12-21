<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Episode;
use App\Models\Series;
use App\Support\EpisodeFilename;
use App\Support\PrivatePosterManager;
use App\Support\ResumableUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\File as FileRule;
use InvalidArgumentException;
use RuntimeException;

class SeriesEpisodeUploadSessionController extends Controller
{
    private const MAX_FILE_SIZE = 2_147_483_648;

    public function store(Request $request, ResumableUpload $uploads): JsonResponse
    {
        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'series_id' => ['required', 'integer', 'exists:series,id'],
            'season_number' => ['required', 'integer', 'min:1', 'max:99'],
            'episode_number' => ['required', 'integer', 'min:1', 'max:99'],
            'filename' => ['required', 'string', 'max:255'],
            'file_size_bytes' => ['required', 'integer', 'min:1', 'max:'.self::MAX_FILE_SIZE],
            'file_last_modified' => ['nullable', 'integer', 'min:0'],
        ], [
            'series_id.required' => 'Choose the TV series for this episode.',
            'series_id.exists' => 'Choose a series that is still in your library.',
            'season_number.required' => 'Choose the season number for this episode.',
            'season_number.integer' => 'The season number must be a whole number.',
            'season_number.min' => 'Season numbers must be at least 1.',
            'season_number.max' => 'Season numbers cannot be greater than 99.',
            'episode_number.required' => 'Enter the episode number.',
            'episode_number.integer' => 'The episode number must be a whole number.',
            'episode_number.min' => 'Episode numbers must be at least 1.',
            'episode_number.max' => 'Episode numbers cannot be greater than 99.',
            'filename.required' => 'Choose an MP4 episode file.',
            'filename.max' => 'Episode filenames must be 255 characters or fewer.',
            'file_size_bytes.required' => 'The episode file size is required.',
            'file_size_bytes.max' => 'Each episode must be 2 GB or smaller.',
        ]);

        $filename = basename(str_replace('\\', '/', $data['filename']));

        if (mb_strlen($filename) > 255) {
            return response()->json([
                'message' => 'Episode filenames must be 255 characters or fewer.',
                'errors' => ['filename' => ['Episode filenames must be 255 characters or fewer.']],
            ], 422);
        }

        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'mp4') {
            return response()->json([
                'message' => 'Episode filenames must use the .mp4 extension.',
                'errors' => ['filename' => ['Episode filenames must use the .mp4 extension.']],
            ], 422);
        }

        $series = Series::query()->findOrFail($data['series_id']);
        abort_unless($series->is_available, 404);

        if ($series->slug === 'friends') {
            return response()->json([
                'message' => 'Friends episodes are managed by the Friends library scanner.',
            ], 422);
        }

        $seasonNumber = (int) $data['season_number'];
        $episodeNumber = (int) $data['episode_number'];

        if ($seasonNumber > $series->season_count) {
            $message = sprintf('Choose a season between 1 and %d for this series.', $series->season_count);

            return response()->json([
                'message' => $message,
                'errors' => ['season_number' => [$message]],
            ], 422);
        }

        $uploadId = $data['upload_id'];
        $userId = (int) $request->user()->getAuthIdentifier();
        $existingEpisode = $series->episodes()
            ->where('season_number', $seasonNumber)
            ->where('episode_number', $episodeNumber)
            ->first();

        if (
            $existingEpisode !== null
            && $existingEpisode->upload_id !== $uploadId
            && Storage::disk('local')->exists($existingEpisode->disk_path)
        ) {
            return response()->json([
                'message' => sprintf(
                    'Season %02d Episode %02d already exists. Remove the existing file before replacing it.',
                    $seasonNumber,
                    $episodeNumber,
                ),
            ], 409);
        }

        try {
            $status = $uploads->begin(
                $userId,
                $uploadId,
                ResumableUpload::SERIES_EPISODE,
                [
                    'series_id' => (int) $series->id,
                    'series_title' => $series->title,
                    'season_number' => $seasonNumber,
                    'episode_number' => $episodeNumber,
                    'filename' => $filename,
                    'file_size_bytes' => (int) $data['file_size_bytes'],
                    'file_last_modified' => (int) ($data['file_last_modified'] ?? 0),
                ],
                $this->storedPath($series, $userId, $uploadId, $seasonNumber),
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json($status)->header('Cache-Control', 'no-cache, private');
    }

    public function show(Request $request, string $uploadId, ResumableUpload $uploads): JsonResponse
    {
        $status = $uploads->status(
            (int) $request->user()->getAuthIdentifier(),
            $uploadId,
            ResumableUpload::SERIES_EPISODE,
        );

        if ($status === null) {
            return response()->json(['message' => 'The episode upload session was not found or has expired.'], 404);
        }

        return response()->json($status)->header('Cache-Control', 'no-cache, private');
    }

    public function update(Request $request, string $uploadId, ResumableUpload $uploads): JsonResponse
    {
        $data = $request->validate([
            'chunk' => ['required', 'file', 'max:4096'],
        ], [
            'chunk.required' => 'Choose the next episode chunk to upload.',
            'chunk.file' => 'The episode chunk could not be read.',
            'chunk.max' => 'Episode chunks must be 4 MB or smaller.',
        ]);

        $contentRange = $request->header('Content-Range');

        if (! is_string($contentRange) || ! preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/', $contentRange, $range)) {
            return response()->json(['message' => 'A valid Content-Range header is required.'], 422);
        }

        try {
            $result = $uploads->append(
                (int) $request->user()->getAuthIdentifier(),
                $uploadId,
                ResumableUpload::SERIES_EPISODE,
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
        ResumableUpload $uploads,
        PrivatePosterManager $posterManager,
    ): JsonResponse {
        $userId = (int) $request->user()->getAuthIdentifier();
        $status = $uploads->status($userId, $uploadId, ResumableUpload::SERIES_EPISODE);

        if ($status === null) {
            return response()->json(['message' => 'The episode upload session was not found or has expired.'], 404);
        }

        if ($status['status'] === 'complete') {
            if (! is_array($status['result'])) {
                throw new RuntimeException('The completed episode upload has no stored result.');
            }

            return response()->json($status['result']);
        }

        if ($status['offset'] !== $status['file_size_bytes']) {
            return response()->json([
                'message' => 'The episode upload is incomplete.',
                'offset' => $status['offset'],
            ], 409);
        }

        $series = Series::query()->find($status['series_id']);

        if ($series === null || ! $series->is_available) {
            return response()->json(['message' => 'The selected series is no longer available.'], 404);
        }

        if ($series->slug === 'friends') {
            return response()->json([
                'message' => 'Friends episodes are managed by the Friends library scanner.',
            ], 422);
        }

        $seasonNumber = (int) $status['season_number'];
        $episodeNumber = (int) $status['episode_number'];

        if ($seasonNumber > $series->season_count) {
            $message = sprintf('Choose a season between 1 and %d for this series.', $series->season_count);

            return response()->json([
                'message' => $message,
                'errors' => ['season_number' => [$message]],
            ], 422);
        }

        $disk = Storage::disk('local');
        $targetPath = $this->storedPath($series, $userId, $uploadId, $seasonNumber);
        $existingUpload = Episode::query()->where('upload_id', $uploadId)->first();

        if (
            $existingUpload !== null
            && (
                $existingUpload->series_id !== $series->id
                || $existingUpload->season_number !== $seasonNumber
                || $existingUpload->episode_number !== $episodeNumber
                || $existingUpload->disk_path !== $targetPath
            )
        ) {
            return response()->json(['message' => 'This upload identifier is already linked to a different episode.'], 409);
        }

        $existingEpisode = $series->episodes()
            ->where('season_number', $seasonNumber)
            ->where('episode_number', $episodeNumber)
            ->first();

        if (
            $existingEpisode !== null
            && $existingEpisode->upload_id !== $uploadId
            && $disk->exists($existingEpisode->disk_path)
        ) {
            return response()->json([
                'message' => sprintf(
                    'Season %02d Episode %02d already exists. Remove the existing file before replacing it.',
                    $seasonNumber,
                    $episodeNumber,
                ),
            ], 409);
        }

        $stagedPath = $uploads->stagedFilePath($userId, $uploadId, ResumableUpload::SERIES_EPISODE);
        $sourcePath = $disk->exists($stagedPath) ? $stagedPath : $targetPath;
        $sourceAbsolutePath = $disk->path($sourcePath);

        if (! is_file($sourceAbsolutePath) || ! is_readable($sourceAbsolutePath)) {
            return response()->json(['message' => 'The uploaded episode could not be read from private storage.'], 500);
        }

        $filename = $status['filename'];
        $episodeFile = new UploadedFile(
            $sourceAbsolutePath,
            $filename,
            null,
            UPLOAD_ERR_OK,
            true,
        );
        $fileValidation = Validator::make(['episode' => $episodeFile], [
            'episode' => ['required', FileRule::types(['mp4'])->max('2048mb'), 'extensions:mp4'],
        ], [
            'episode.max' => 'Each episode must be 2 GB or smaller.',
            'episode.extensions' => 'Episode filenames must use the .mp4 extension.',
            'episode.mimes' => 'Only valid MP4 video content can be uploaded.',
        ]);

        if ($fileValidation->fails()) {
            return response()->json([
                'message' => 'The uploaded file is not a valid MP4 episode.',
                'errors' => $fileValidation->errors(),
            ], 422);
        }

        $disk->makeDirectory(dirname($targetPath));

        if (! $disk->exists($targetPath) && ! $disk->move($stagedPath, $targetPath)) {
            Log::error('Uploaded episode could not be moved to its private library location.', [
                'upload_id' => $uploadId,
                'series_id' => $series->id,
            ]);

            return response()->json(['message' => 'The episode could not be saved to private storage.'], 500);
        }

        $expectedSize = (int) $status['file_size_bytes'];

        if ($disk->size($targetPath) !== $expectedSize) {
            return response()->json(['message' => 'The saved episode size does not match the completed upload.'], 409);
        }

        $subtitleStem = dirname($targetPath).'/'.pathinfo($filename, PATHINFO_FILENAME);
        $subtitlePath = null;

        foreach (['vtt', 'srt'] as $extension) {
            if ($disk->exists($subtitleStem.'.'.$extension)) {
                $subtitlePath = $subtitleStem.'.'.$extension;

                break;
            }
        }

        $episode = $series->episodes()->updateOrCreate(
            [
                'season_number' => $seasonNumber,
                'episode_number' => $episodeNumber,
            ],
            [
                'upload_id' => $uploadId,
                'title' => EpisodeFilename::title(
                    $filename,
                    EpisodeFilename::parse($filename),
                    $episodeNumber,
                ),
                'filename' => $filename,
                'disk_path' => $targetPath,
                'subtitle_path' => $subtitlePath,
                'is_available' => true,
            ],
        );

        $poster = $posterManager->ensure($targetPath, [
            'type' => 'episode',
            'title' => $episode->title,
            'season_number' => $seasonNumber,
            'episode_number' => $episodeNumber,
        ]);

        if ($poster['error'] !== null) {
            Log::warning('Series episode poster could not be generated after upload.', [
                'episode_id' => $episode->id,
                'series_id' => $series->id,
                'filename' => $filename,
                'error' => $poster['error'],
            ]);
        }

        $response = [
            'message' => 'Episode uploaded.',
            'episode' => [
                'id' => (int) $episode->getKey(),
                'series' => $series->title,
                'season' => $seasonNumber,
                'number' => $episodeNumber,
                'title' => $episode->title,
            ],
            'poster_ready' => $poster['path'] !== null,
            'poster_source' => $poster['source'],
            'warning' => $poster['error'],
        ];

        if (! $uploads->markComplete($userId, $uploadId, ResumableUpload::SERIES_EPISODE, $response)) {
            Log::error('Uploaded episode was saved but its resumable session could not be marked complete.', [
                'upload_id' => $uploadId,
                'episode_id' => $episode->id,
            ]);

            return response()->json([
                'message' => 'The episode was saved, but upload completion could not be confirmed. Retry completion safely.',
            ], 500);
        }

        return response()->json($response, $episode->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, string $uploadId, ResumableUpload $uploads): JsonResponse
    {
        $userId = (int) $request->user()->getAuthIdentifier();
        $status = $uploads->status($userId, $uploadId, ResumableUpload::SERIES_EPISODE);

        if ($status === null) {
            return response()->json(['message' => 'The episode upload session was not found or has expired.'], 404);
        }

        if ($status['status'] === 'complete') {
            return response()->json(['message' => 'A completed episode upload cannot be canceled.'], 409);
        }

        if (! $uploads->cancel($userId, $uploadId, ResumableUpload::SERIES_EPISODE)) {
            return response()->json(['message' => 'The episode upload session could not be canceled.'], 500);
        }

        return response()->json(['message' => 'Episode upload canceled.']);
    }

    private function storedPath(Series $series, int $userId, string $uploadId, int $seasonNumber): string
    {
        return sprintf(
            'series/%s/Season %02d/%d-%s.mp4',
            $series->slug,
            $seasonNumber,
            $userId,
            $uploadId,
        );
    }
}
