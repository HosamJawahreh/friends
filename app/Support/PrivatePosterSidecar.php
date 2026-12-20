<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class PrivatePosterSidecar
{
    private const EXTENSIONS = ['webp', 'jpg', 'jpeg', 'png'];

    public function find(string $videoPath): ?string
    {
        foreach (self::EXTENSIONS as $extension) {
            $posterPath = $this->path($videoPath, $extension);

            if (Storage::disk('local')->exists($posterPath)) {
                return $posterPath;
            }
        }

        return null;
    }

    public function path(string $videoPath, string $extension): string
    {
        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw new InvalidArgumentException('Unsupported private poster extension.');
        }

        $directory = pathinfo($videoPath, PATHINFO_DIRNAME);
        $filename = pathinfo($videoPath, PATHINFO_FILENAME);
        $basePath = ($directory === '.' ? '' : rtrim($directory, '/').'/').$filename.'.poster';

        return $basePath.'.'.$extension;
    }
}
