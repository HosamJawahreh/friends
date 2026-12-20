<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PrivateMediaLibrary
{
    public function path(string $relativePath): ?string
    {
        $root = realpath(Storage::disk('local')->path(''));
        $path = realpath(Storage::disk('local')->path($relativePath));

        if ($root === false || $path === false || ! str_starts_with($path, $root.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $path;
    }

    public function stream(string $relativePath, ?string $rangeHeader): BinaryFileResponse
    {
        $path = $this->path($relativePath);
        abort_unless($path !== null && is_file($path) && is_readable($path), 404);

        $headers = [
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Type' => 'video/mp4',
            'X-Accel-Buffering' => 'no',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $response = new BinaryFileResponse($path, 200, $headers);
        $response->setPrivate();
        $response->setMaxAge(0);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }
}
