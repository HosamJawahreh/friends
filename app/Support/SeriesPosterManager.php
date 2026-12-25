<?php

namespace App\Support;

use App\Models\SeriesImport;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SeriesPosterManager
{
    public function __construct(private FilmohubPosterDownloader $downloader) {}

    public function ensure(SeriesImport $import, bool $force = false): ?string
    {
        $series = $import->series;
        if ($series === null) {
            throw new RuntimeException('The series record for this import is unavailable.');
        }

        $metadata = $import->source_metadata ?? [];
        $posterUrl = $metadata['poster_url'] ?? null;
        if (! is_string($posterUrl) || trim($posterUrl) === '') {
            return null;
        }

        $disk = Storage::disk('local');
        if (! $force && is_string($series->poster_path) && $series->poster_path !== ''
            && $disk->exists($series->poster_path)) {
            return $series->poster_path;
        }

        if (preg_match('/^[a-z0-9-]+$/', $series->slug) !== 1) {
            throw new RuntimeException('The series poster destination is invalid.');
        }

        $posterPath = 'series/'.$series->slug.'/poster.webp';
        $posterContents = $this->downloader->download($posterUrl);
        $disk->makeDirectory(dirname($posterPath));
        if (! $disk->put($posterPath, $posterContents)) {
            throw new RuntimeException('The official series poster could not be saved to private storage.');
        }

        $series->update(['poster_path' => $posterPath]);
        $metadata['poster_status'] = 'available';
        $import->update(['source_metadata' => $metadata]);

        return $posterPath;
    }
}
