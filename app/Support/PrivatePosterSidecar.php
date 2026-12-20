<?php

namespace App\Support;

use finfo;
use Illuminate\Support\Facades\Storage;

class PrivatePosterSidecar
{
    public function find(string $videoPath): ?string
    {
        $posterPath = $this->path($videoPath);
        $absolutePath = Storage::disk('local')->path($posterPath);

        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            return null;
        }

        return (new finfo(FILEINFO_MIME_TYPE))->file($absolutePath) === 'image/webp'
            ? $posterPath
            : null;
    }

    public function path(string $videoPath): string
    {
        $directory = pathinfo($videoPath, PATHINFO_DIRNAME);
        $filename = pathinfo($videoPath, PATHINFO_FILENAME);
        $basePath = $directory === '.' ? '' : rtrim($directory, '/').'/';

        return $basePath.$filename.'.poster.webp';
    }
}
