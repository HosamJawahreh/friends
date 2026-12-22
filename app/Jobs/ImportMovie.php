<?php

namespace App\Jobs;

use App\Exceptions\MovieImportCancelledException;
use App\Models\MovieImport;
use App\Support\InternetArchiveMovieProvider;
use App\Support\MovieImportIdentity;
use App\Support\MovieLibraryWriter;
use App\Support\MovieSourceBrowser;
use App\Support\PosterArtworkGenerator;
use Illuminate\Contracts\Process\InvokedProcess;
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

    private const MAX_BYTES = 2_147_483_648;

    public function __construct(public int $importId, public bool $directDownload = false) {}

    public function handle(MovieSourceBrowser $browser, InternetArchiveMovieProvider $archive, MovieImportIdentity $identity, MovieLibraryWriter $writer, PosterArtworkGenerator $posters): void
    {
        $claimableStatuses = $this->directDownload ? ['starting'] : ['queued'];
        $claimed = MovieImport::query()->whereKey($this->importId)->whereIn('status', $claimableStatuses)->update([
            'status' => 'running', 'phase' => 'Finding source', 'progress_percent' => 0,
            'downloaded_bytes' => 0, 'error' => null,
        ]);
        if ($claimed === 0) {
            return;
        }

        $import = MovieImport::query()->findOrFail($this->importId);
        $directory = 'movies/.imports/'.$import->getKey();
        $posterPath = null;
        $disk = Storage::disk('local');
        $disk->makeDirectory($directory);

        try {
            $this->ensureImportIsRunning();

            if ($identity->existsInMovies($import->title)) {
                throw new RuntimeException('This movie is already in the library.');
            }

            $variants = $import->source === 'Internet Archive'
                ? ($archive->resolve($import->source_url)['variants'] ?? [])
                : $this->resolveBrowserVariants($browser, $import->source_url);
            $this->ensureImportIsRunning();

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
                $this->ensureImportIsRunning();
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

            $publishing = MovieImport::query()->whereKey($this->importId)->where('status', 'running')->update([
                'status' => 'publishing',
                'phase' => 'Saving movie',
                'progress_percent' => 97,
            ]);
            if ($publishing === 0) {
                throw new MovieImportCancelledException;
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
        } catch (MovieImportCancelledException) {
            return;
        } catch (Throwable $exception) {
            MovieImport::query()->whereKey($this->importId)->whereIn('status', ['running', 'publishing'])->update([
                'status' => 'failed',
                'phase' => 'Failed',
                'error' => mb_substr($exception->getMessage(), 0, 1000),
            ]);
        } finally {
            if ($posterPath !== null && ! MovieImport::query()->whereKey($this->importId)->where('status', 'complete')->exists()) {
                $disk->delete($posterPath);
            }
            $disk->deleteDirectory($directory);
        }
    }

    /** @param array<int, array<string, mixed>> $variants */
    private function download(MovieImport $import, array $variants, string $referer, string $temporary, FilesystemAdapter $disk): ?string
    {
        $lastError = 'No source produced a complete movie within the 2 GB limit.';

        foreach ($variants as $variant) {
            $this->ensureImportIsRunning();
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
                $this->ensureImportIsRunning();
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
            $process = null;
            $cancelled = false;
            $terminationSignal = defined('SIGTERM') ? (int) constant('SIGTERM') : 15;
            $process = Process::timeout(6800)->start($ffmpegCommand, function (string $type, string $output) use ($import, $sourceDuration, &$buffer, &$outTimeMicroseconds, &$downloadedBytes, &$lastSavedAt, &$process, &$cancelled, $terminationSignal): void {
                if (! $this->isImportRunning()) {
                    $cancelled = true;
                    if ($process instanceof InvokedProcess && $process->running()) {
                        $process->signal($terminationSignal);
                    }

                    return;
                }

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
            if (! $this->isImportRunning()) {
                $cancelled = true;
                if ($process->running()) {
                    $process->signal($terminationSignal);
                }
            }
            $result = $process->wait();
            if ($cancelled || ! $this->isImportRunning()) {
                throw new MovieImportCancelledException;
            }
            $bytes = $disk->exists($temporary) ? $disk->size($temporary) : 0;

            if ($bytes > self::MAX_BYTES) {
                $lastError = 'The source version exceeded the 2 GB file limit.';

                continue;
            }

            if ($result->failed() || $bytes < 10_000_000) {
                $lastError = trim($result->errorOutput()) ?: 'The source stream was unavailable or returned too little data.';

                continue;
            }

            $import->update(['phase' => 'Verifying movie', 'progress_percent' => 96, 'downloaded_bytes' => $bytes]);

            $probe = Process::timeout(30)->run([
                'ffprobe', '-v', 'error', '-show_entries', 'format=duration',
                '-of', 'default=noprint_wrappers=1:nokey=1', $disk->path($temporary),
            ]);
            $this->ensureImportIsRunning();
            $duration = (float) trim($probe->output());
            if ($probe->failed() || $duration < $sourceDuration * 0.98) {
                $lastError = 'Downloaded file ended before the source movie finished.';

                continue;
            }

            return null;
        }

        return $lastError;
    }

    private function ensureImportIsRunning(): void
    {
        if (! $this->isImportRunning()) {
            throw new MovieImportCancelledException;
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function resolveBrowserVariants(MovieSourceBrowser $browser, string $sourceUrl): array
    {
        try {
            return $browser->run('resolve', $sourceUrl)['variants'] ?? [];
        } catch (Throwable) {
            return [];
        }
    }

    private function isImportRunning(): bool
    {
        return MovieImport::query()->whereKey($this->importId)->where('status', 'running')->exists();
    }
}
