<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PrivateMediaLibrary
{
    private const MAX_RANGE_SIZE = 8 * 1024 * 1024;

    public function path(string $relativePath): ?string
    {
        $rootPath = Storage::disk('local')->path('');
        $candidatePath = Storage::disk('local')->path($relativePath);
        clearstatcache(true, $rootPath);
        clearstatcache(true, $candidatePath);

        $root = realpath($rootPath) ?: rtrim($rootPath, DIRECTORY_SEPARATOR);
        $path = realpath($candidatePath);

        if ($path === false && is_file($candidatePath) && is_readable($candidatePath)) {
            $path = $candidatePath;
        }

        if ($root === false || $path === false || ! str_starts_with($path, $root.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $path;
    }

    public function binaryStream(string $relativePath): BinaryFileResponse
    {
        $path = $this->path($relativePath);
        abort_unless($path !== null && is_file($path) && is_readable($path), 404);

        $response = new BinaryFileResponse($path, 200, [
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Type' => 'video/mp4',
            'X-Accel-Buffering' => 'no',
            'X-Content-Type-Options' => 'nosniff',
            'X-LiteSpeed-Location' => $path,
            'X-Sendfile' => $path,
        ]);
        $response->setPrivate();
        $response->setMaxAge(0);

        return $response;
    }

    public function download(string $relativePath, string $filename, string $contentType): StreamedResponse
    {
        $path = $this->path($relativePath);
        abort_unless($path !== null && is_file($path) && is_readable($path), 404);
        $handle = fopen($path, 'rb');
        abort_if($handle === false, 404);

        return response()->streamDownload(function () use ($handle): void {
            if (function_exists('set_time_limit')) {
                set_time_limit(0);
            }

            $this->streamFile($handle, 0, null);
        }, $filename, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Type' => $contentType,
            'X-Accel-Buffering' => 'no',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function stream(string $relativePath, ?string $rangeHeader, bool $allowRanges = true): StreamedResponse
    {
        $path = $this->path($relativePath);
        abort_unless($path !== null && is_file($path) && is_readable($path), 404);

        $size = filesize($path);
        abort_if($size === false, 404);

        $start = 0;
        $end = max(0, $size - 1);
        $status = 200;

        if ($rangeHeader !== null) {
            if (
                ! preg_match('/^bytes=(\d*)-(\d*)$/', trim($rangeHeader), $range)
                || ($range[1] === '' && $range[2] === '')
                || $size === 0
            ) {
                return $this->rangeNotSatisfiable($size);
            }

            if ($range[1] === '') {
                $suffixLength = (int) $range[2];

                if ($suffixLength < 1) {
                    return $this->rangeNotSatisfiable($size);
                }

                $start = max(0, $size - min($suffixLength, self::MAX_RANGE_SIZE));
                $end = $size - 1;
            } else {
                $start = (int) $range[1];

                if ($start >= $size) {
                    return $this->rangeNotSatisfiable($size);
                }

                $requestedEnd = $range[2] === '' ? $size - 1 : (int) $range[2];
                $maxEnd = $start + min(self::MAX_RANGE_SIZE - 1, $size - 1 - $start);
                $end = min($requestedEnd, $maxEnd);
            }

            if ($start >= $size || $start > $end) {
                return $this->rangeNotSatisfiable($size);
            }

            $status = 206;
        }

        $length = $status === 206 ? $end - $start + 1 : $size;
        $handle = fopen($path, 'rb');
        abort_if($handle === false, 404);

        $headers = [
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Length' => (string) $length,
            'Content-Type' => 'video/mp4',
            'X-Accel-Buffering' => 'no',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($allowRanges) {
            $headers['Accept-Ranges'] = 'bytes';
        }

        if ($status === 206) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        return response()->stream(function () use ($handle, $start, $length): void {
            $this->streamFile($handle, $start, $length);
        }, $status, $headers);
    }

    /**
     * @param  resource  $handle
     */
    private function streamFile(mixed $handle, int $start, ?int $length): void
    {
        try {
            if ($start > 0 && fseek($handle, $start) !== 0) {
                throw new \RuntimeException('Unable to seek to the requested private media range.');
            }

            $remaining = $length;

            while (($remaining === null || $remaining > 0) && ! feof($handle)) {
                $chunk = fread($handle, $remaining === null ? 1024 * 1024 : min(1024 * 1024, $remaining));

                if ($chunk === false) {
                    throw new \RuntimeException('Unable to read the requested private media file.');
                }

                if ($chunk === '') {
                    break;
                }

                echo $chunk;

                if ($remaining !== null) {
                    $remaining -= strlen($chunk);
                }

                if (ob_get_level() > 0) {
                    ob_flush();
                }

                flush();

                if (connection_aborted()) {
                    break;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    private function rangeNotSatisfiable(int $size): StreamedResponse
    {
        return response()->stream(fn () => null, 416, [
            'Accept-Ranges' => 'bytes',
            'Content-Range' => "bytes */{$size}",
            'Content-Length' => '0',
        ]);
    }
}
