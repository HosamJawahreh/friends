<?php

namespace App\Support;

use App\Models\Movie;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;

class MovieLibraryWriter
{
    public function __construct(
        private PrivatePosterManager $posterManager,
        private BrowserMoviePreparer $browserMoviePreparer,
        private PrivateMediaLibrary $mediaLibrary,
        private LiveSchemaGuard $schemaGuard,
    ) {}

    /**
     * @return array{movie: Movie, poster: array{path: string|null, source: string|null, error: string|null, warning: string|null}}
     */
    public function store(
        string $storedPath,
        string $filename,
        int $fileSize,
        string $title,
        string $description,
        string $posterPath,
        ?string $uploadId = null,
    ): array {
        $attributes = [
            'title' => trim($title),
            'description' => trim($description),
            'filename' => $filename,
            'disk_path' => $storedPath,
            'poster_path' => $posterPath,
            'file_size_bytes' => $fileSize,
            'is_available' => true,
        ];

        $movie = $uploadId === null
            ? Movie::query()->create($attributes)
            : Movie::query()->firstOrCreate(
                ['upload_id' => $uploadId],
                ['upload_id' => $uploadId, ...$attributes],
            );

        $poster = $this->posterManager->ensure($storedPath, [
            'type' => 'movie',
            'title' => (string) $movie->getAttribute('title'),
        ]);

        if ($poster['error'] !== null) {
            Log::warning('Movie poster could not be generated after upload.', [
                'movie_id' => (int) $movie->getKey(),
                'filename' => $filename,
                'error' => $poster['error'],
            ]);
        }

        try {
            $this->schemaGuard->ensureMovieStreamColumns();
            $absolutePath = $this->mediaLibrary->path($storedPath);

            if ($absolutePath !== null) {
                $this->browserMoviePreparer->publish($movie, $absolutePath);
            }
        } catch (RuntimeException|ProcessFailedException $exception) {
            Log::warning('New movie could not be published to a browser-stream mirror.', [
                'movie_id' => (int) $movie->getKey(),
                'filename' => $filename,
                'error' => $exception->getMessage(),
            ]);
        }

        return [
            'movie' => $movie,
            'poster' => $poster,
        ];
    }
}
