<?php

namespace App\Support;

use Illuminate\Support\Str;

class MovieFilename
{
    public function title(string $filename): string
    {
        $stem = pathinfo(basename(str_replace('\\', '/', $filename)), PATHINFO_FILENAME);
        $normalized = Str::of($stem)
            ->replaceMatches('/[._]+/u', ' ')
            ->squish()
            ->toString();
        $title = preg_replace(
            '/\s+(?:2160p|1080p|720p|480p|4k|uhd|hdr10?|web[- ]?dl|web[- ]?rip|blu[- ]?ray|brrip|hdtv|x26[45]|h26[45]|hevc|av1|aac|dts(?:-hd)?|ddp\d*|truehd|proper|repack|yify|rarbg)\b.*$/iu',
            '',
            $normalized,
        );

        $title = trim($title ?? $normalized);

        return $title !== '' ? $title : ($normalized !== '' ? $normalized : 'Untitled movie');
    }
}
