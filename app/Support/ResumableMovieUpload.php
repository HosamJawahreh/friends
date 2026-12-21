<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

class ResumableMovieUpload
{
    public const CHUNK_SIZE = ResumableUpload::CHUNK_SIZE;

    public function __construct(private ResumableUpload $uploads) {}

    /**
     * @param  array{
     *     title: string,
     *     description: string,
     *     filename: string,
     *     file_size_bytes: int,
     *     file_last_modified: int
     * }  $details
     * @return array<string, mixed>
     */
    public function begin(int $userId, string $uploadId, array $details, ?string $posterContents): array
    {
        return $this->uploads->begin(
            $userId,
            $uploadId,
            ResumableUpload::MOVIE,
            $details,
            "movies/{$userId}/{$uploadId}.mp4",
            $posterContents,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function status(int $userId, string $uploadId): ?array
    {
        return $this->uploads->status($userId, $uploadId, ResumableUpload::MOVIE);
    }

    /**
     * @return array{accepted: bool, offset: int}
     */
    public function append(
        int $userId,
        string $uploadId,
        UploadedFile $chunk,
        int $start,
        int $end,
        int $total,
    ): array {
        return $this->uploads->append(
            $userId,
            $uploadId,
            ResumableUpload::MOVIE,
            $chunk,
            $start,
            $end,
            $total,
        );
    }

    public function stagedFilePath(int $userId, string $uploadId): string
    {
        return $this->uploads->stagedFilePath($userId, $uploadId, ResumableUpload::MOVIE);
    }

    public function stagedPosterPath(int $userId, string $uploadId): string
    {
        return $this->uploads->stagedAttachmentPath($userId, $uploadId, ResumableUpload::MOVIE);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function markComplete(int $userId, string $uploadId, array $result): bool
    {
        return $this->uploads->markComplete($userId, $uploadId, ResumableUpload::MOVIE, $result);
    }

    public function cancel(int $userId, string $uploadId): bool
    {
        return $this->uploads->cancel($userId, $uploadId, ResumableUpload::MOVIE);
    }
}
