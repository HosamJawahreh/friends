<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PrivateMediaLibrary
{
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
}
