<?php

namespace App\Support;

use App\Models\Series;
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

        return $this->applyMetadata($series, $import->source_metadata ?? [], $force, $import);
    }

    /** @param array<string, mixed> $metadata */
    public function applyMetadata(
        Series $series,
        array $metadata,
        bool $force = false,
        ?SeriesImport $import = null,
    ): ?string {
        $description = is_string($metadata['description'] ?? null)
            ? trim($metadata['description'])
            : '';
        $hasOfficialId = is_numeric($metadata['tmdb_id'] ?? null) && (int) $metadata['tmdb_id'] > 0;
        if ($hasOfficialId && $description !== '') {
            $series->update(['description' => $description]);
        }
        if ($hasOfficialId) {
            $metadata['metadata_sources'] = array_values(array_unique([
                ...(is_array($metadata['metadata_sources'] ?? null)
                    ? array_filter($metadata['metadata_sources'], 'is_string')
                    : []),
                'TMDb',
            ]));
            $fieldSources = is_array($metadata['metadata_field_sources'] ?? null)
                ? $metadata['metadata_field_sources']
                : [];
            if ($description !== '') {
                $fieldSources['description'] = 'TMDb';
            }
            if (is_string($metadata['poster_url'] ?? null)) {
                $fieldSources['poster'] = 'TMDb';
            }
            $metadata['metadata_field_sources'] = $fieldSources;
            $import?->update(['source_metadata' => $metadata]);
        }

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

        $series->update([
            'poster_path' => $posterPath,
            ...($hasOfficialId && $description !== '' ? ['description' => $description] : []),
        ]);
        $metadata['poster_status'] = 'available';
        $import?->update(['source_metadata' => $metadata]);

        return $posterPath;
    }
}
