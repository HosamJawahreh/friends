<?php

namespace App\Jobs;

use App\Models\MovieImport;
use App\Support\MovieImportIdentity;
use App\Support\MovieLibraryWriter;
use App\Support\MovieSourceBrowser;
use App\Support\PosterArtworkGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ImportMovie implements ShouldQueue
{
    use Queueable;

    public int $timeout = 7200;

    public int $tries = 1;

    private const MAX_BYTES = 2_000_000_000;

    public function __construct(public int $importId) {}

    public function handle(MovieSourceBrowser $browser, MovieImportIdentity $identity, MovieLibraryWriter $writer, PosterArtworkGenerator $posters): void
    {
        $claimed = MovieImport::query()->whereKey($this->importId)->where('status', 'queued')->update([
            'status' => 'running', 'phase' => 'Finding source', 'progress_percent' => 0,
            'downloaded_bytes' => 0, 'error' => null,
        ]);
        if ($claimed === 0) {
            return;
        }

        $import = MovieImport::query()->findOrFail($this->importId);
        $directory = 'movies/.imports/'.$import->getKey();
        $disk = Storage::disk('local');
        $disk->makeDirectory($directory);

        try {
            if ($identity->existsInMovies($import->title)) {
                throw new RuntimeException('This movie is already in the library.');
            }

            try {
                $variants = $browser->run('resolve', $import->source_url)['variants'] ?? [];
            } catch (Throwable) {
                $variants = [];
            }

            $temporary = $directory.'/movie.mp4';
            $lastError = $this->download($import, $variants, $import->source_url, $temporary, $disk);

            if ($lastError !== null && $import->source === 'FaselHD') {
                try {
                    $fallback = $browser->run('search', $import->title, 'EgyDead')['results'][0] ?? null;
                    if ($fallback !== null) {
                        $fallbackVariants = $browser->run('resolve', $fallback['url'])['variants'] ?? [];
                        $lastError = $this->download($import, $fallbackVariants, $fallback['url'], $temporary, $disk);
                        if ($lastError === null) {
                            $import->update(['source' => 'EgyDead', 'source_url' => $fallback['url'], 'poster_url' => $fallback['poster'] ?? $import->poster_url]);
                        }
                    }
                } catch (Throwable $exception) {
                    $lastError = $exception->getMessage();
                }
            }

            if ($lastError !== null) {
                throw new RuntimeException(mb_substr($lastError, 0, 500));
            }

            $import->update(['phase' => 'Saving movie', 'progress_percent' => 97]);

            $name = 'Movie.Import.'.$import->getKey().'.mp4';
            $destination = 'movies/'.$name;
            $posterPath = 'movies/Movie.Import.'.$import->getKey().'.poster.webp';

            if ($import->poster_url && in_array(parse_url($import->poster_url, PHP_URL_HOST), ['static.faselhdcdn.com', 'tv10.egydead.live', 'archive.org'], true)) {
                try {
                    $response = Http::timeout(30)->get($import->poster_url);
                    if ($response->successful() && strlen($response->body()) <= 8_000_000) {
                        $artwork = $posters->convertToPortraitWebp($response->body());
                        $disk->put($posterPath, $artwork['contents']);
                    }
                } catch (Throwable) {
                    // The library writer can generate a private fallback poster.
                }
            }

            if (! $disk->move($temporary, $destination)) {
                throw new RuntimeException('Unable to store the verified movie.');
            }

            try {
                $movie = $writer->store($destination, $name, $disk->size($destination), $import->title, '', $posterPath)['movie'];
                $import->update(['status' => 'complete', 'phase' => 'Complete', 'progress_percent' => 100, 'movie_id' => $movie->getKey()]);
            } catch (Throwable $exception) {
                $disk->delete([$destination, $posterPath]);
                throw $exception;
            }
        } catch (Throwable $exception) {
            $import->update(['status' => 'failed', 'phase' => 'Failed', 'error' => mb_substr($exception->getMessage(), 0, 1000)]);
        } finally {
            $disk->deleteDirectory($directory);
        }
    }

    /** @param array<int, array<string, mixed>> $variants */
    private function download(MovieImport $import, array $variants, string $referer, string $temporary, FilesystemAdapter $disk): ?string
    {
        $lastError = 'No source produced a complete movie under 2 GB.';

        foreach ($variants as $variant) {
            $disk->delete($temporary);
            $import->update(['phase' => 'Checking stream', 'progress_percent' => 0, 'downloaded_bytes' => 0]);
            $url = $variant['url'] ?? '';
            if (! is_string($url) || ! str_starts_with($url, 'https://')) {
                continue;
            }

            $sourceDuration = (float) ($variant['duration'] ?? 0);
            if ($sourceDuration <= 0) {
                $sourceProbe = Process::timeout(30)->run([
                    'ffprobe', '-v', 'error', '-headers', "Referer: {$referer}\r\n",
                    '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $url,
                ]);
                $sourceDuration = $sourceProbe->successful() ? (float) trim($sourceProbe->output()) : 0;
            }

            if ($sourceDuration < 1200) {
                $lastError = 'Source movie duration could not be verified.';

                continue;
            }

            $ffmpegCommand = ['ffmpeg', '-nostdin', '-y', '-loglevel', 'error', '-nostats', '-stats_period', '1', '-progress', 'pipe:1', '-rw_timeout', '30000000', '-referer', $variant['referer'] ?? $referer];
            if (($variant['format'] ?? null) === 'hls') {
                array_push($ffmpegCommand, '-allowed_extensions', 'ALL', '-f', 'hls');
            }
            array_push($ffmpegCommand,
                '-i', $url, '-map', '0:v:0', '-map', '0:a:0?', '-c', 'copy',
                '-movflags', '+faststart', '-fs', (string) self::MAX_BYTES,
                $disk->path($temporary),
            );
            $import->update(['phase' => 'Downloading', 'progress_percent' => 0]);
            $buffer = '';
            $outTimeMicroseconds = 0;
            $downloadedBytes = 0;
            $lastSavedAt = 0.0;
            $result = Process::timeout(6800)->run($ffmpegCommand, function (string $type, string $output) use ($import, $sourceDuration, &$buffer, &$outTimeMicroseconds, &$downloadedBytes, &$lastSavedAt): void {
                if ($type !== 'out') {
                    return;
                }

                $buffer .= $output;
                while (($newline = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $newline));
                    $buffer = substr($buffer, $newline + 1);
                    if (str_starts_with($line, 'out_time_us=') || str_starts_with($line, 'out_time_ms=')) {
                        $outTimeMicroseconds = max($outTimeMicroseconds, (int) substr($line, strpos($line, '=') + 1));
                    } elseif (str_starts_with($line, 'total_size=')) {
                        $downloadedBytes = max($downloadedBytes, (int) substr($line, 11));
                    } elseif ($line === 'progress=continue' || $line === 'progress=end') {
                        if (microtime(true) - $lastSavedAt < 2 && $line !== 'progress=end') {
                            continue;
                        }
                        $percent = min(95, (int) floor($outTimeMicroseconds / ($sourceDuration * 1_000_000) * 95));
                        $import->update(['progress_percent' => max(0, $percent), 'downloaded_bytes' => $downloadedBytes]);
                        $lastSavedAt = microtime(true);
                    }
                }
            });
            $bytes = $disk->exists($temporary) ? $disk->size($temporary) : 0;

            if ($result->failed() || $bytes < 10_000_000 || $bytes >= self::MAX_BYTES) {
                $lastError = trim($result->errorOutput()) ?: 'The stream was unavailable or exceeded 2 GB.';

                continue;
            }

            $import->update(['phase' => 'Verifying movie', 'progress_percent' => 96, 'downloaded_bytes' => $bytes]);

            $probe = Process::timeout(30)->run([
                'ffprobe', '-v', 'error', '-show_entries', 'format=duration',
                '-of', 'default=noprint_wrappers=1:nokey=1', $disk->path($temporary),
            ]);
            $duration = (float) trim($probe->output());
            if ($probe->failed() || $duration < $sourceDuration * 0.98) {
                $lastError = 'Downloaded file ended before the source movie finished.';

                continue;
            }

            return null;
        }

        return $lastError;
    }
}
