<?php

namespace App\Support;

use App\Models\Movie;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class MovieSubtitleRetryService
{
    public function __construct(private FilmohubSubtitleProvider $subtitles) {}

    /**
     * @return 'attached'|'no_match'|'not_configured'|'providers_unavailable'|'media_unavailable'|'failed'|'already_attached'
     */
    public function retry(Movie $candidate, bool $refreshCache = false): string
    {
        $movie = Movie::query()->find($candidate->getKey());
        if ($movie === null || ! $movie->is_available) {
            return 'media_unavailable';
        }
        if ($movie->subtitle_path !== null) {
            return 'already_attached';
        }

        $disk = Storage::disk('local');
        $sourceMetadata = $movie->source_metadata ?? [];
        if (! $disk->exists($movie->disk_path)) {
            $sourceMetadata['subtitle_status'] = 'unavailable';
            $sourceMetadata['subtitle_auto_retry_attempted'] = true;
            $sourceMetadata['subtitle_retry_error'] = 'The saved movie file is unavailable.';
            unset($sourceMetadata['subtitle_auto_retry_after']);
            $movie->update(['source_metadata' => $sourceMetadata]);
            Log::notice('Movie subtitle retry skipped because movie media is unavailable.', [
                'movie_id' => $movie->getKey(),
            ]);

            return 'media_unavailable';
        }

        $title = is_string($sourceMetadata['original_title'] ?? null)
            ? $sourceMetadata['original_title']
            : $movie->title;
        $year = is_numeric($sourceMetadata['year'] ?? null)
            ? (int) $sourceMetadata['year']
            : (preg_match('/\b((?:19|20)\d{2})\b/', $movie->title, $yearMatch) === 1 ? (int) $yearMatch[1] : null);
        $temporarySubtitlePath = null;

        try {
            $subtitle = $this->subtitles->downloadBestMatch(
                $title,
                $year,
                is_string($sourceMetadata['imdb_id'] ?? null) ? $sourceMetadata['imdb_id'] : null,
                null,
                null,
                'movies/.subtitle-retries/movie-'.$movie->getKey(),
                is_string($sourceMetadata['selected_filename'] ?? null) ? $sourceMetadata['selected_filename'] : null,
                $refreshCache,
            );
            $temporarySubtitlePath = $subtitle['path'];
            $subtitlePath = null;

            if (is_string($temporarySubtitlePath)) {
                $extension = strtolower(pathinfo($temporarySubtitlePath, PATHINFO_EXTENSION));
                if (! in_array($extension, ['srt', 'vtt'], true)) {
                    throw new RuntimeException('The subtitle provider returned an unsupported file type.');
                }

                $destination = dirname($movie->disk_path).'/'.pathinfo($movie->disk_path, PATHINFO_FILENAME).'.ar.'.$extension;
                if ($disk->exists($destination)) {
                    $disk->delete($temporarySubtitlePath);
                } elseif (! $disk->move($temporarySubtitlePath, $destination)) {
                    throw new RuntimeException('The verified Arabic subtitle could not be saved beside the movie.');
                }
                $subtitlePath = $destination;
            }

            $sourceMetadata['subtitle_status'] = $subtitlePath === null ? $subtitle['status'] : 'attached';
            $sourceMetadata['subtitle_auto_retry_attempted'] = true;
            $sourceMetadata['subtitle_retry_last_attempt_at'] = now()->toIso8601String();
            unset($sourceMetadata['subtitle_auto_retry_after'], $sourceMetadata['subtitle_retry_error']);
            if (is_array($subtitle['metadata'] ?? null)) {
                $sourceMetadata['subtitle_metadata'] = $subtitle['metadata'];
            } else {
                unset($sourceMetadata['subtitle_metadata']);
            }

            $movie->update([
                'source_metadata' => $sourceMetadata,
                'subtitle_path' => $subtitlePath,
                'subtitle_language' => $subtitlePath === null ? null : 'ar',
            ]);

            if ($subtitlePath === null) {
                Log::notice($subtitle['status'] === 'unavailable'
                    ? 'Movie subtitle providers were unavailable.'
                    : 'Movie subtitle retry found no Arabic match.', [
                        'movie_id' => $movie->getKey(),
                        'status' => $subtitle['status'],
                    ]);

                return $subtitle['status'] === 'unavailable'
                    ? 'providers_unavailable'
                    : $subtitle['status'];
            }

            Log::info('Movie subtitle retry attached an Arabic subtitle.', [
                'movie_id' => $movie->getKey(),
                'provider' => $sourceMetadata['subtitle_metadata']['provider'] ?? null,
            ]);

            return 'attached';
        } catch (Throwable $exception) {
            if (is_string($temporarySubtitlePath)) {
                $disk->delete($temporarySubtitlePath);
            }
            $sourceMetadata['subtitle_status'] = 'unavailable';
            $sourceMetadata['subtitle_auto_retry_attempted'] = true;
            $sourceMetadata['subtitle_retry_last_attempt_at'] = now()->toIso8601String();
            $sourceMetadata['subtitle_retry_error'] = 'The movie subtitle retry could not be completed.';
            unset($sourceMetadata['subtitle_auto_retry_after']);
            $movie->update(['source_metadata' => $sourceMetadata]);
            Log::warning('Movie subtitle retry failed.', [
                'movie_id' => $movie->getKey(),
                'exception' => $exception::class,
            ]);

            return 'failed';
        }
    }
}
