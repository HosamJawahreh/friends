<?php

namespace App\Console\Commands;

use App\Models\Movie;
use App\Models\Series;
use App\Models\SeriesImport;
use App\Support\FilmohubPosterDownloader;
use App\Support\OfficialMovieMetadataResolver;
use App\Support\OfficialSeriesMetadataResolver;
use App\Support\SeriesPosterManager;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

#[Signature('friends:refresh-official-metadata {--force : Save exact official matches and refresh private posters}')]
#[Description('Refresh official movie and series descriptions and posters')]
class RefreshOfficialMetadata extends Command
{
    public function handle(
        OfficialMovieMetadataResolver $movieResolver,
        OfficialSeriesMetadataResolver $seriesResolver,
        FilmohubPosterDownloader $posterDownloader,
        SeriesPosterManager $seriesPosters,
    ): int {
        $force = (bool) $this->option('force');
        $counts = ['updated' => 0, 'unmatched' => 0, 'incomplete' => 0, 'failed' => 0];
        if (! $force) {
            $this->components->warn('Dry run only; no records or posters will be changed. Pass --force to write updates.');
        }

        Movie::query()->orderBy('id')->chunkById(50, function (Collection $movies) use (
            $movieResolver,
            $posterDownloader,
            $force,
            &$counts,
        ): void {
            foreach ($movies as $movie) {
                $result = $this->refreshMovie($movie, $movieResolver, $posterDownloader, $force);
                $counts[$result]++;
            }
        });

        Series::query()->orderBy('id')->chunkById(50, function (Collection $seriesBatch) use (
            $seriesResolver,
            $seriesPosters,
            $force,
            &$counts,
        ): void {
            $importsBySeries = SeriesImport::query()
                ->whereIn('series_id', $seriesBatch->modelKeys())
                ->orderByDesc('id')
                ->get(['id', 'series_id', 'source_metadata'])
                ->groupBy('series_id');

            foreach ($seriesBatch as $series) {
                $import = $importsBySeries->get($series->getKey())?->first();
                $sourceMetadata = $import instanceof SeriesImport ? ($import->source_metadata ?? []) : [];
                $year = $this->metadataYear($sourceMetadata['year'] ?? null, $series->title);
                $tmdbId = $this->positiveInteger($sourceMetadata['tmdb_id'] ?? null);

                try {
                    $metadata = $seriesResolver->resolve($series->title, $year, $tmdbId);
                } catch (RuntimeException $exception) {
                    Log::warning('Official series metadata refresh failed.', [
                        'series_id' => $series->getKey(),
                        'reason' => $exception->getMessage(),
                    ]);
                    $counts['failed']++;

                    continue;
                }

                if ($metadata === null) {
                    $this->components->warn("No unique official series match found for {$series->title}.");
                    $counts['unmatched']++;

                    continue;
                }

                $sourceMetadata = [
                    ...$sourceMetadata,
                    'year' => $metadata['year'],
                    'tmdb_id' => $metadata['tmdb_id'],
                    'description' => $metadata['description'],
                    'poster_url' => $metadata['poster_url'],
                    'metadata_sources' => ['TMDb'],
                    'metadata_field_sources' => [
                        ...($metadata['description'] !== '' ? ['description' => 'TMDb'] : []),
                        ...(is_string($metadata['poster_url']) ? ['poster' => 'TMDb'] : []),
                    ],
                ];

                if (! $force) {
                    $this->line("Would refresh series metadata and poster: {$series->title}");
                    $counts[$metadata['description'] !== '' && is_string($metadata['poster_url']) ? 'updated' : 'incomplete']++;

                    continue;
                }

                try {
                    $posterPath = $seriesPosters->applyMetadata($series, $sourceMetadata, true, $import);
                } catch (RuntimeException $exception) {
                    Log::warning('Official series metadata could not be saved.', [
                        'series_id' => $series->getKey(),
                        'reason' => $exception->getMessage(),
                    ]);
                    $counts['failed']++;

                    continue;
                }

                if ($metadata['description'] === '' || $posterPath === null) {
                    $this->components->warn("Official metadata was incomplete for series {$series->title}.");
                    $counts['incomplete']++;

                    continue;
                }

                $counts['updated']++;
            }
        });

        $this->components->info(
            "{$counts['updated']} refreshed; {$counts['unmatched']} without a unique exact match; ".
            "{$counts['incomplete']} missing official fields; {$counts['failed']} request or save failure(s).",
        );

        return $counts['unmatched'] + $counts['incomplete'] + $counts['failed'] > 0
            ? self::FAILURE
            : self::SUCCESS;
    }

    private function refreshMovie(
        Movie $movie,
        OfficialMovieMetadataResolver $resolver,
        FilmohubPosterDownloader $posterDownloader,
        bool $force,
    ): string {
        $sourceMetadata = $movie->source_metadata ?? [];
        $year = $this->metadataYear($sourceMetadata['year'] ?? null, $movie->title);
        $tmdbId = $this->positiveInteger($sourceMetadata['tmdb_id'] ?? null);

        try {
            $metadata = $resolver->resolve($movie->title, $year, $tmdbId);
        } catch (RuntimeException $exception) {
            Log::warning('Official movie metadata refresh failed.', [
                'movie_id' => $movie->getKey(),
                'reason' => $exception->getMessage(),
            ]);

            return 'failed';
        }

        if ($metadata === null) {
            $this->components->warn("No unique official movie match found for {$movie->title}.");

            return 'unmatched';
        }

        $hasDescription = trim($metadata['description']) !== '';
        $hasPoster = is_string($metadata['poster_url']);
        if (! $force) {
            $this->line("Would refresh movie metadata and poster: {$movie->title}");

            return $hasDescription && $hasPoster ? 'updated' : 'incomplete';
        }

        $updates = [];
        if ($hasDescription) {
            $updates['description'] = $metadata['description'];
        }

        if ($hasPoster) {
            try {
                $posterContents = $posterDownloader->download($metadata['poster_url']);
                $posterPath = $this->moviePosterPath($movie);
            } catch (RuntimeException $exception) {
                Log::warning('Official movie poster could not be downloaded.', [
                    'movie_id' => $movie->getKey(),
                    'reason' => $exception->getMessage(),
                ]);

                return 'failed';
            }

            $disk = Storage::disk('local');
            $disk->makeDirectory(dirname($posterPath));
            if (! $disk->put($posterPath, $posterContents)) {
                Log::warning('Official movie poster could not be saved.', ['movie_id' => $movie->getKey()]);

                return 'failed';
            }

            $updates['poster_path'] = $posterPath;
            $sourceMetadata['poster_url'] = $metadata['poster_url'];
        }

        $sourceMetadata['year'] = $metadata['year'] ?? $year;
        $sourceMetadata['tmdb_id'] = $metadata['tmdb_id'];
        $sourceMetadata['metadata_sources'] = array_values(array_unique([
            ...$this->stringValues($sourceMetadata['metadata_sources'] ?? null),
            'TMDb',
        ]));
        $fieldSources = is_array($sourceMetadata['metadata_field_sources'] ?? null)
            ? $sourceMetadata['metadata_field_sources']
            : [];
        if ($hasDescription) {
            $fieldSources['description'] = 'TMDb';
        }
        if ($hasPoster) {
            $fieldSources['poster'] = 'TMDb';
        }
        $sourceMetadata['metadata_field_sources'] = $fieldSources;
        $updates['source_metadata'] = $sourceMetadata;
        $movie->update($updates);

        return $hasDescription && $hasPoster ? 'updated' : 'incomplete';
    }

    private function moviePosterPath(Movie $movie): string
    {
        $path = $movie->poster_path;
        if (! is_string($path) || trim($path) === '') {
            $videoPath = $movie->disk_path;
            if (! is_string($videoPath) || trim($videoPath) === '' || str_starts_with($videoPath, '/')) {
                throw new RuntimeException('The movie poster destination is invalid.');
            }

            $pathInfo = pathinfo($videoPath);
            $directory = $pathInfo['dirname'] === '.' ? '' : trim($pathInfo['dirname'], '/').'/';
            $path = $directory.$pathInfo['filename'].'.poster.webp';
        }

        if (str_starts_with($path, '/')
            || array_intersect(['.', '..'], explode('/', $path)) !== []
            || trim($path) === '') {
            throw new RuntimeException('The movie poster destination is invalid.');
        }

        return $path;
    }

    private function metadataYear(mixed $year, string $title): ?int
    {
        if (is_numeric($year) && (int) $year >= 1888) {
            return (int) $year;
        }

        return preg_match('/(?<!\d)((?:19|20)\d{2})(?!\d)/u', $title, $match) === 1
            ? (int) $match[1]
            : null;
    }

    private function positiveInteger(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** @return list<string> */
    private function stringValues(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter($values, 'is_string')) : [];
    }
}
