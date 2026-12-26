<?php

namespace App\Support;

use App\Models\Movie;
use App\Models\User;
use App\Notifications\NewMovieAvailable;
use Illuminate\Support\Facades\Log;
use Throwable;

class MovieLibraryWriter
{
    public function __construct(private PrivatePosterManager $posterManager) {}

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

        User::query()->whereNotNull('email')->each(function (User $user) use ($movie): void {
            try {
                $user->notify(new NewMovieAvailable($movie));
            } catch (Throwable $exception) {
                Log::error('A new-movie notification could not be sent.', [
                    'movie_id' => $movie->getKey(),
                    'user_id' => $user->getKey(),
                    'exception' => $exception::class,
                ]);
            }
        });

        return [
            'movie' => $movie,
            'poster' => $poster,
        ];
    }
}
