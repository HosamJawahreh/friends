<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class ResumableUpload
{
    public const CHUNK_SIZE = 4 * 1024 * 1024;

    public const MOVIE = 'movie';

    public const SERIES_EPISODE = 'series-episode';

    private const SESSION_LIFETIME = 604800;

    private const UPLOAD_TYPES = [
        self::MOVIE => [
            'directory' => 'movie-uploads',
            'staged_filename' => 'movie.part',
            'label' => 'movie',
            'attachment_filename' => 'poster.webp',
        ],
        self::SERIES_EPISODE => [
            'directory' => 'series-episode-uploads',
            'staged_filename' => 'episode.part',
            'label' => 'episode',
            'attachment_filename' => null,
        ],
    ];

    /**
     * @param  array<string, int|string>  $details
     * @return array<string, mixed>
     */
    public function begin(
        int $userId,
        string $uploadId,
        string $type,
        array $details,
        string $targetPath,
        ?string $attachmentContents = null,
    ): array {
        $configuration = $this->configuration($type);
        $this->ensureUploadId($uploadId, $type);
        $this->ensureDetails($details, $configuration['label']);
        $this->ensureTargetPath($targetPath, $configuration['label']);

        if ($attachmentContents !== null && $configuration['attachment_filename'] === null) {
            throw new InvalidArgumentException('This upload type does not accept an attachment.');
        }

        $this->removeExpiredSessions($userId, $type);

        $manifestPath = $this->manifestPath($userId, $uploadId, $type);
        $disk = Storage::disk('local');

        if ($disk->exists($manifestPath)) {
            $manifest = $this->readManifest($userId, $uploadId, $type);

            if ($manifest === null) {
                throw new RuntimeException("The {$configuration['label']} upload session could not be read.");
            }

            foreach ($details as $key => $value) {
                if ((string) ($manifest[$key] ?? '') !== (string) $value) {
                    throw new InvalidArgumentException('This upload identifier is already in use for a different file.');
                }
            }

            $existingTargetPath = $manifest['target_path'] ?? $this->legacyTargetPath($type, $userId, $uploadId);

            if ($existingTargetPath !== $targetPath) {
                throw new InvalidArgumentException('This upload identifier is already in use for a different file.');
            }

            return $this->statusFor($manifest, $userId, $uploadId, $type);
        }

        $directory = $this->directory($userId, $uploadId, $type);
        $disk->makeDirectory($directory);

        if (
            $attachmentContents !== null
            && ! $disk->put($directory.'/'.$configuration['attachment_filename'], $attachmentContents)
        ) {
            $disk->deleteDirectory($directory);

            throw new RuntimeException("The uploaded {$configuration['label']} attachment could not be saved to private storage.");
        }

        $manifest = [
            'upload_id' => $uploadId,
            'user_id' => $userId,
            'upload_type' => $type,
            'target_path' => $targetPath,
            ...$details,
            'created_at' => now()->timestamp,
            'status' => 'uploading',
            'result' => null,
        ];

        if (! $disk->put($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR))) {
            $disk->deleteDirectory($directory);

            throw new RuntimeException("The {$configuration['label']} upload session could not be saved to private storage.");
        }

        return $this->statusFor($manifest, $userId, $uploadId, $type);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function status(int $userId, string $uploadId, string $type): ?array
    {
        $this->configuration($type);

        if (! Str::isUuid($uploadId)) {
            return null;
        }

        $manifest = $this->readManifest($userId, $uploadId, $type);

        if ($manifest === null) {
            return null;
        }

        if ($this->isExpired($manifest)) {
            Storage::disk('local')->deleteDirectory($this->directory($userId, $uploadId, $type));

            return null;
        }

        return $this->statusFor($manifest, $userId, $uploadId, $type);
    }

    /**
     * @return array{accepted: bool, offset: int}
     */
    public function append(
        int $userId,
        string $uploadId,
        string $type,
        UploadedFile $chunk,
        int $start,
        int $end,
        int $total,
    ): array {
        $configuration = $this->configuration($type);
        $this->ensureUploadId($uploadId, $type);
        $manifest = $this->readManifest($userId, $uploadId, $type);

        if ($manifest === null || $this->isExpired($manifest)) {
            throw new InvalidArgumentException("The {$configuration['label']} upload session was not found or has expired.");
        }

        if (($manifest['status'] ?? null) !== 'uploading') {
            throw new InvalidArgumentException("This {$configuration['label']} upload session is already complete.");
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
            throw new InvalidArgumentException("The uploaded chunk does not match the {$configuration['label']} upload session.");
        }

        $disk = Storage::disk('local');
        $relativePath = $this->stagedFilePath($userId, $uploadId, $type);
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

            throw new RuntimeException("The {$configuration['label']} chunk could not be opened for private storage.");
        }

        $locked = false;

        try {
            if (! flock($destination, LOCK_EX)) {
                throw new RuntimeException("The {$configuration['label']} upload could not acquire its storage lock.");
            }

            $locked = true;

            if (fseek($destination, 0, SEEK_END) !== 0) {
                throw new RuntimeException("The {$configuration['label']} upload offset could not be read.");
            }

            $offset = ftell($destination);

            if ($offset === false) {
                throw new RuntimeException("The {$configuration['label']} upload offset could not be read.");
            }

            if ($offset !== $start) {
                return ['accepted' => false, 'offset' => $offset];
            }

            $copiedBytes = stream_copy_to_stream($source, $destination);

            if ($copiedBytes !== $chunkSize || ! fflush($destination)) {
                throw new RuntimeException("The {$configuration['label']} chunk could not be written completely.");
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

    public function stagedFilePath(int $userId, string $uploadId, string $type): string
    {
        $configuration = $this->configuration($type);
        $this->ensureUploadId($uploadId, $type);

        return $this->directory($userId, $uploadId, $type).'/'.$configuration['staged_filename'];
    }

    public function stagedAttachmentPath(int $userId, string $uploadId, string $type): string
    {
        $configuration = $this->configuration($type);
        $this->ensureUploadId($uploadId, $type);

        if ($configuration['attachment_filename'] === null) {
            throw new InvalidArgumentException('This upload type does not have a staged attachment.');
        }

        return $this->directory($userId, $uploadId, $type).'/'.$configuration['attachment_filename'];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function markComplete(int $userId, string $uploadId, string $type, array $result): bool
    {
        $this->configuration($type);
        $this->ensureUploadId($uploadId, $type);
        $manifest = $this->readManifest($userId, $uploadId, $type);

        if ($manifest === null) {
            return false;
        }

        $manifest['status'] = 'complete';
        $manifest['result'] = $result;

        return Storage::disk('local')->put(
            $this->manifestPath($userId, $uploadId, $type),
            json_encode($manifest, JSON_THROW_ON_ERROR),
        );
    }

    public function cancel(int $userId, string $uploadId, string $type): bool
    {
        $this->configuration($type);

        if (! Str::isUuid($uploadId)) {
            return false;
        }

        $manifest = $this->readManifest($userId, $uploadId, $type);

        if ($manifest === null || ($manifest['status'] ?? null) === 'complete') {
            return false;
        }

        return Storage::disk('local')->deleteDirectory($this->directory($userId, $uploadId, $type));
    }

    private function ensureUploadId(string $uploadId, string $type): void
    {
        $configuration = $this->configuration($type);

        if (! Str::isUuid($uploadId)) {
            throw new InvalidArgumentException("The {$configuration['label']} upload identifier is invalid.");
        }
    }

    /**
     * @param  array<string, int|string>  $details
     */
    private function ensureDetails(array $details, string $label): void
    {
        $reservedKeys = [
            'upload_id',
            'user_id',
            'upload_type',
            'target_path',
            'created_at',
            'status',
            'result',
            'chunk_size',
            'offset',
        ];

        if (
            array_intersect($reservedKeys, array_keys($details)) !== []
            || ! isset($details['file_size_bytes'])
            || ! is_int($details['file_size_bytes'])
            || $details['file_size_bytes'] < 1
        ) {
            throw new InvalidArgumentException("The {$label} upload details are invalid.");
        }
    }

    private function ensureTargetPath(string $targetPath, string $label): void
    {
        if (
            $targetPath === ''
            || str_starts_with($targetPath, '/')
            || str_contains($targetPath, '\\')
            || str_contains($targetPath, "\0")
            || preg_match('#(^|/)\.\.?(/|$)#', $targetPath)
        ) {
            throw new InvalidArgumentException("The {$label} upload destination is invalid.");
        }
    }

    /**
     * @return array{directory: string, staged_filename: string, label: string, attachment_filename: string|null}
     */
    private function configuration(string $type): array
    {
        $configuration = self::UPLOAD_TYPES[$type] ?? null;

        if ($configuration === null) {
            throw new InvalidArgumentException('The upload type is invalid.');
        }

        return $configuration;
    }

    private function directory(int $userId, string $uploadId, string $type): string
    {
        $configuration = $this->configuration($type);

        return 'tmp/'.$configuration['directory']."/{$userId}/{$uploadId}";
    }

    private function manifestPath(int $userId, string $uploadId, string $type): string
    {
        return $this->directory($userId, $uploadId, $type).'/manifest.json';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readManifest(int $userId, string $uploadId, string $type): ?array
    {
        $disk = Storage::disk('local');
        $path = $this->manifestPath($userId, $uploadId, $type);

        if (! $disk->exists($path)) {
            return null;
        }

        $manifest = json_decode($disk->get($path), true, flags: JSON_THROW_ON_ERROR);

        if (! \is_array($manifest)) {
            return null;
        }

        if (
            (int) ($manifest['user_id'] ?? 0) !== $userId
            || ($manifest['upload_type'] ?? self::MOVIE) !== $type
        ) {
            return null;
        }

        return $manifest;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function statusFor(array $manifest, int $userId, string $uploadId, string $type): array
    {
        $disk = Storage::disk('local');
        $filePath = $this->stagedFilePath($userId, $uploadId, $type);
        $storedPath = $manifest['target_path'] ?? $this->legacyTargetPath($type, $userId, $uploadId);
        $fileSize = $disk->exists($filePath)
            ? $disk->size($filePath)
            : ($storedPath !== null && $disk->exists($storedPath) ? $disk->size($storedPath) : 0);
        $expectedSize = (int) $manifest['file_size_bytes'];

        if ($fileSize > $expectedSize) {
            $label = $this->configuration($type)['label'];

            throw new RuntimeException("The staged {$label} is larger than its declared upload size.");
        }

        $privateKeys = array_fill_keys([
            'upload_id',
            'user_id',
            'upload_type',
            'target_path',
            'created_at',
            'status',
            'result',
        ], true);

        return [
            'upload_id' => $uploadId,
            ...array_diff_key($manifest, $privateKeys),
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

    private function removeExpiredSessions(int $userId, string $type): void
    {
        $disk = Storage::disk('local');
        $configuration = $this->configuration($type);
        $userDirectory = "tmp/{$configuration['directory']}/{$userId}";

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

    private function legacyTargetPath(string $type, int $userId, string $uploadId): ?string
    {
        return $type === self::MOVIE ? "movies/{$userId}/{$uploadId}.mp4" : null;
    }
}
