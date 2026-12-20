<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class ResumableMovieUpload
{
    public const CHUNK_SIZE = 4 * 1024 * 1024;

    private const SESSION_LIFETIME = 604800;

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
        $this->ensureUploadId($uploadId);
        $this->removeExpiredSessions($userId);

        $manifestPath = $this->manifestPath($userId, $uploadId);
        $disk = Storage::disk('local');

        if ($disk->exists($manifestPath)) {
            $manifest = $this->readManifest($userId, $uploadId);

            if ($manifest === null) {
                throw new RuntimeException('The movie upload session could not be read.');
            }

            foreach (['title', 'description', 'filename', 'file_size_bytes', 'file_last_modified'] as $key) {
                if ((string) ($manifest[$key] ?? '') !== (string) $details[$key]) {
                    throw new InvalidArgumentException('This upload identifier is already in use for a different file.');
                }
            }

            return $this->statusFor($manifest, $userId, $uploadId);
        }

        $directory = $this->directory($userId, $uploadId);
        $disk->makeDirectory($directory);

        if ($posterContents !== null && ! $disk->put($directory.'/poster.webp', $posterContents)) {
            $disk->deleteDirectory($directory);

            throw new RuntimeException('The uploaded movie poster could not be saved to private storage.');
        }

        $manifest = [
            'upload_id' => $uploadId,
            'user_id' => $userId,
            ...$details,
            'created_at' => now()->timestamp,
            'status' => 'uploading',
            'result' => null,
        ];

        if (! $disk->put($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR))) {
            $disk->deleteDirectory($directory);

            throw new RuntimeException('The movie upload session could not be saved to private storage.');
        }

        return $this->statusFor($manifest, $userId, $uploadId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function status(int $userId, string $uploadId): ?array
    {
        if (! Str::isUuid($uploadId)) {
            return null;
        }

        $manifest = $this->readManifest($userId, $uploadId);

        if ($manifest === null) {
            return null;
        }

        if ($this->isExpired($manifest)) {
            Storage::disk('local')->deleteDirectory($this->directory($userId, $uploadId));

            return null;
        }

        return $this->statusFor($manifest, $userId, $uploadId);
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
        $this->ensureUploadId($uploadId);
        $manifest = $this->readManifest($userId, $uploadId);

        if ($manifest === null || $this->isExpired($manifest)) {
            throw new InvalidArgumentException('The movie upload session was not found or has expired.');
        }

        if (($manifest['status'] ?? null) !== 'uploading') {
            throw new InvalidArgumentException('This movie upload session is already complete.');
        }

        $chunkSize = $chunk->getSize();

        if (
            $chunkSize === false
            || $chunkSize < 1
            || $chunkSize > self::CHUNK_SIZE
            || $total !== (int) $manifest['file_size_bytes']
            || $start < 0
            || $end !== $start + $chunkSize - 1
            || $end >= $total
        ) {
            throw new InvalidArgumentException('The uploaded chunk does not match the movie upload session.');
        }

        $disk = Storage::disk('local');
        $relativePath = $this->stagedFilePath($userId, $uploadId);
        $disk->makeDirectory(dirname($relativePath));
        $destination = fopen($disk->path($relativePath), 'c+b');
        $source = fopen($chunk->getPathname(), 'rb');

        if ($destination === false || $source === false) {
            if (\is_resource($destination)) {
                fclose($destination);
            }

            if (\is_resource($source)) {
                fclose($source);
            }

            throw new RuntimeException('The movie chunk could not be opened for private storage.');
        }

        $locked = false;

        try {
            if (! flock($destination, LOCK_EX)) {
                throw new RuntimeException('The movie upload could not acquire its storage lock.');
            }

            $locked = true;

            if (fseek($destination, 0, SEEK_END) !== 0) {
                throw new RuntimeException('The movie upload offset could not be read.');
            }

            $offset = ftell($destination);

            if ($offset === false) {
                throw new RuntimeException('The movie upload offset could not be read.');
            }

            if ($offset !== $start) {
                return ['accepted' => false, 'offset' => $offset];
            }

            $copiedBytes = stream_copy_to_stream($source, $destination);

            if ($copiedBytes !== $chunkSize || ! fflush($destination)) {
                throw new RuntimeException('The movie chunk could not be written completely.');
            }

            return ['accepted' => true, 'offset' => $offset + $copiedBytes];
        } finally {
            if ($locked) {
                flock($destination, LOCK_UN);
            }

            fclose($destination);
            fclose($source);
        }
    }

    public function stagedFilePath(int $userId, string $uploadId): string
    {
        $this->ensureUploadId($uploadId);

        return $this->directory($userId, $uploadId).'/movie.part';
    }

    public function stagedPosterPath(int $userId, string $uploadId): string
    {
        $this->ensureUploadId($uploadId);

        return $this->directory($userId, $uploadId).'/poster.webp';
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function markComplete(int $userId, string $uploadId, array $result): bool
    {
        $this->ensureUploadId($uploadId);
        $manifest = $this->readManifest($userId, $uploadId);

        if ($manifest === null) {
            return false;
        }

        $manifest['status'] = 'complete';
        $manifest['result'] = $result;

        return Storage::disk('local')->put(
            $this->manifestPath($userId, $uploadId),
            json_encode($manifest, JSON_THROW_ON_ERROR),
        );
    }

    public function cancel(int $userId, string $uploadId): bool
    {
        if (! Str::isUuid($uploadId)) {
            return false;
        }

        $manifest = $this->readManifest($userId, $uploadId);

        if ($manifest === null || ($manifest['status'] ?? null) === 'complete') {
            return false;
        }

        return Storage::disk('local')->deleteDirectory($this->directory($userId, $uploadId));
    }

    private function ensureUploadId(string $uploadId): void
    {
        if (! Str::isUuid($uploadId)) {
            throw new InvalidArgumentException('The movie upload identifier is invalid.');
        }
    }

    private function directory(int $userId, string $uploadId): string
    {
        return "tmp/movie-uploads/{$userId}/{$uploadId}";
    }

    private function manifestPath(int $userId, string $uploadId): string
    {
        return $this->directory($userId, $uploadId).'/manifest.json';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readManifest(int $userId, string $uploadId): ?array
    {
        $disk = Storage::disk('local');
        $path = $this->manifestPath($userId, $uploadId);

        if (! $disk->exists($path)) {
            return null;
        }

        $manifest = json_decode($disk->get($path), true, flags: JSON_THROW_ON_ERROR);

        if (! \is_array($manifest) || (int) ($manifest['user_id'] ?? 0) !== $userId) {
            return null;
        }

        return $manifest;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function statusFor(array $manifest, int $userId, string $uploadId): array
    {
        $disk = Storage::disk('local');
        $filePath = $this->stagedFilePath($userId, $uploadId);
        $storedPath = "movies/{$userId}/{$uploadId}.mp4";
        $fileSize = $disk->exists($filePath)
            ? $disk->size($filePath)
            : ($disk->exists($storedPath) ? $disk->size($storedPath) : 0);
        $expectedSize = (int) $manifest['file_size_bytes'];

        if ($fileSize > $expectedSize) {
            throw new RuntimeException('The staged movie is larger than its declared upload size.');
        }

        return [
            'upload_id' => $uploadId,
            'filename' => $manifest['filename'],
            'file_size_bytes' => $expectedSize,
            'file_last_modified' => (int) $manifest['file_last_modified'],
            'title' => $manifest['title'],
            'description' => $manifest['description'],
            'chunk_size' => self::CHUNK_SIZE,
            'offset' => $fileSize,
            'status' => $manifest['status'],
            'result' => $manifest['result'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function isExpired(array $manifest): bool
    {
        return (int) ($manifest['created_at'] ?? 0) < now()->timestamp - self::SESSION_LIFETIME;
    }

    private function removeExpiredSessions(int $userId): void
    {
        $disk = Storage::disk('local');
        $userDirectory = "tmp/movie-uploads/{$userId}";

        foreach ($disk->directories($userDirectory) as $directory) {
            $manifestPath = $directory.'/manifest.json';

            if (! $disk->exists($manifestPath)) {
                $disk->deleteDirectory($directory);

                continue;
            }

            $manifest = json_decode($disk->get($manifestPath), true, flags: JSON_THROW_ON_ERROR);

            if (! \is_array($manifest) || $this->isExpired($manifest)) {
                $disk->deleteDirectory($directory);
            }
        }
    }
}
