<?php

namespace App\Jobs;

use App\Exceptions\MovieImportCancelledException;
use App\Models\MovieImport;
use App\Support\MediaResponseUrlValidator;
use App\Support\MovieImportIdentity;
use App\Support\MovieLibraryWriter;
use App\Support\MovieSourceBrowser;
use App\Support\PosterArtworkGenerator;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

class ImportMovie implements ShouldQueue
{
    use Queueable;

    public int $timeout = 7200;

    public int $tries = 1;

    private const MAX_BYTES = 2_147_483_648;

    /** @param array<string, mixed>|null $resolvedVariant */
    public function __construct(public int $importId, public bool $directDownload = false, public ?array $resolvedVariant = null) {}

    public function handle(MovieImportIdentity $identity, MovieLibraryWriter $writer, PosterArtworkGenerator $posters, MovieSourceBrowser $browser, MediaResponseUrlValidator $mediaValidator, ?ExecutableFinder $executableFinder = null): void
    {
        $executableFinder ??= new ExecutableFinder;
        $diagnosticId = (string) Str::uuid();
        $claimableStatuses = $this->directDownload ? ['starting'] : ['queued'];
        $claimed = MovieImport::query()->whereKey($this->importId)->whereIn('status', $claimableStatuses)->update([
            'status' => 'running', 'phase' => 'Finding source', 'progress_percent' => 0,
            'downloaded_bytes' => 0, 'error' => null,
        ]);
        if ($claimed === 0) {
            return;
        }

        $import = MovieImport::query()->findOrFail($this->importId);
        $sourceUrls = $import->source_metadata['sources'] ?? [$import->source => $import->source_url];
        $downloadCandidates = [];
        foreach (config('movie_imports.providers') as $provider) {
            $sourceUrl = $sourceUrls[$provider] ?? null;
            if (! is_string($sourceUrl)) {
                continue;
            }

            if ($provider === $import->source && is_array($this->resolvedVariant)) {
                $downloadCandidates[] = ['provider' => $provider, 'source_url' => $sourceUrl, 'variant' => $this->resolvedVariant];
            }

            try {
                $resolved = $browser->run('resolve', $sourceUrl, $provider);
            } catch (Throwable $exception) {
                Log::notice('Movie provider could not resolve a fresh download URL.', [
                    'import_id' => $this->importId,
                    'provider' => $provider,
                    'error' => $this->sanitizeDiagnosticText($exception->getMessage()),
                ]);

                continue;
            }
            $resolvedVariants = $resolved['variants'] ?? [];
            $preferredQuality = $import->source_metadata['selected_quality'] ?? null;
            $downloadVariant = collect($resolvedVariants)->first(
                fn (mixed $variant): bool => is_array($variant) && ($variant['quality'] ?? null) === $preferredQuality,
            ) ?? ($resolvedVariants[0] ?? null);
            if (is_array($downloadVariant)) {
                $downloadCandidates[] = ['provider' => $provider, 'source_url' => $sourceUrl, 'variant' => $downloadVariant];
            }
        }
        $downloadCandidates = array_values(array_filter($downloadCandidates, fn (array $candidate): bool => is_string($candidate['variant']['url'] ?? null)
            && $this->isApprovedMediaUrl($candidate['variant']['url'])
        ));
        if ($downloadCandidates === []) {
            $import->update([
                'status' => 'failed',
                'phase' => 'Source unavailable',
                'error' => 'No provider returned a validated downloadable movie file.',
            ]);

            return;
        }
        $directory = 'movies/.imports/'.$import->getKey();
        $posterPath = null;
        $disk = Storage::disk('local');

        try {
            Log::info('Movie import started.', [
                'diagnostic_id' => $diagnosticId,
                'import_id' => $this->importId,
                'source' => $import->source,
                'source_host' => parse_url($import->source_url, PHP_URL_HOST),
            ]);
            $disk->makeDirectory($directory);
            $this->ensureImportIsRunning();

            if ($identity->existsInMovies($import->title)) {
                throw new RuntimeException('This movie is already in the library.');
            }

            $temporary = $directory.'/movie.mp4';
            $lastError = 'No provider returned a validated downloadable movie file.';
            $downloaded = false;
            foreach ($downloadCandidates as $candidate) {
                $provider = $candidate['provider'];
                $sourceUrl = $candidate['source_url'];
                try {
                    $downloadVariant = $mediaValidator->validate($candidate['variant'], $sourceUrl);
                } catch (Throwable $exception) {
                    $lastError = $this->sanitizeDiagnosticText($exception->getMessage());
                    Log::notice('Movie provider media preflight failed; trying the next provider.', [
                        'diagnostic_id' => $diagnosticId,
                        'import_id' => $this->importId,
                        'provider' => $provider,
                        'quality' => $candidate['variant']['quality'] ?? null,
                        'server' => $candidate['variant']['server'] ?? null,
                        'reason' => $lastError,
                    ]);

                    continue;
                }
                $import->source = $provider;
                $import->source_url = $sourceUrl;
                $import->source_metadata = array_merge($import->source_metadata ?? [], [
                    'selected_provider' => $provider,
                    'selected_source_url' => $sourceUrl,
                    'selected_quality' => $downloadVariant['quality'] ?? '',
                    'selected_server' => $downloadVariant['server'] ?? parse_url($downloadVariant['url'], PHP_URL_HOST),
                    'selected_filename' => $downloadVariant['filename'] ?? '',
                ]);
                $import->save();

                $this->ensureImportIsRunning();
                try {
                    $lastError = $this->download(
                        $import,
                        [$downloadVariant],
                        $downloadVariant['referer'] ?? $sourceUrl,
                        $temporary,
                        $disk,
                        $diagnosticId,
                        $executableFinder,
                    );
                } catch (MovieImportCancelledException $exception) {
                    throw $exception;
                } catch (Throwable $exception) {
                    $lastError = $this->sanitizeDiagnosticText($exception->getMessage());
                    Log::notice('Movie provider download attempt failed; trying the next provider.', [
                        'diagnostic_id' => $diagnosticId,
                        'import_id' => $this->importId,
                        'provider' => $provider,
                        'quality' => $downloadVariant['quality'] ?? null,
                        'server' => $downloadVariant['server'] ?? null,
                        'reason' => $lastError,
                    ]);
                }

                if ($lastError === null) {
                    $downloaded = true;
                    break;
                }

                Log::notice('Movie provider file failed verification; trying the next provider.', [
                    'diagnostic_id' => $diagnosticId,
                    'import_id' => $this->importId,
                    'provider' => $provider,
                    'quality' => $downloadVariant['quality'] ?? null,
                    'server' => $downloadVariant['server'] ?? null,
                    'reason' => $this->sanitizeDiagnosticText($lastError),
                ]);
            }
            if (! $downloaded) {
                throw new RuntimeException(mb_substr($lastError, 0, 500));
            }

            $import->update(['phase' => 'Saving movie', 'progress_percent' => 97]);

            $name = 'Movie.Import.'.$import->getKey().'.mp4';
            $destination = 'movies/'.$name;
            $posterPath = 'movies/Movie.Import.'.$import->getKey().'.poster.webp';

            if ($import->poster_url && in_array(parse_url($import->poster_url, PHP_URL_HOST), ['images.aflaam.com', 'aflaam.com', 'web6.topcinema.fan', 'topcineema.guru', 'mycima.fly', 'image.tmdb.org'], true)) {
                try {
                    $response = Http::timeout(30)->withoutRedirecting()->get($import->poster_url);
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
                $movie = $writer->store($destination, $name, $disk->size($destination), $import->title, $import->description ?? '', $posterPath)['movie'];
                if (is_array($import->source_metadata)) {
                    $movie->update(['source_metadata' => $import->source_metadata]);
                }
                $import->update(['status' => 'complete', 'phase' => 'Complete', 'progress_percent' => 100, 'movie_id' => $movie->getKey()]);
                Log::info('Movie import completed.', [
                    'diagnostic_id' => $diagnosticId,
                    'import_id' => $this->importId,
                    'source' => $import->source,
                    'source_host' => parse_url($import->source_url, PHP_URL_HOST),
                    'downloaded_bytes' => $disk->size($destination),
                ]);
            } catch (Throwable $exception) {
                $disk->delete([$destination, $posterPath]);
                throw $exception;
            }
        } catch (MovieImportCancelledException) {
            return;
        } catch (Throwable $exception) {
            $safeError = $this->sanitizeDiagnosticText($exception->getMessage());
            Log::warning('Movie import failed.', [
                'diagnostic_id' => $diagnosticId,
                'import_id' => $this->importId,
                'source' => $import->source,
                'source_host' => parse_url($import->source_url, PHP_URL_HOST),
                'phase' => $import->phase,
                'exception' => $exception::class,
                'error' => $safeError,
            ]);
            MovieImport::query()->whereKey($this->importId)->whereIn('status', ['running', 'publishing'])->update([
                'status' => 'failed',
                'phase' => 'Failed',
                'error' => mb_substr($safeError, 0, 800).' (Diagnostic reference: '.$diagnosticId.')',
            ]);
        } finally {
            if ($posterPath !== null && ! MovieImport::query()->whereKey($this->importId)->where('status', 'complete')->exists()) {
                $disk->delete($posterPath);
            }
            $disk->deleteDirectory($directory);
        }
    }

    /** @param array<int, array<string, mixed>> $variants */
    private function download(MovieImport $import, array $variants, string $referer, string $temporary, FilesystemAdapter $disk, string $diagnosticId, ExecutableFinder $executableFinder): ?string
    {
        $lastError = 'No source produced a complete movie within the 2 GB limit.';
        if ($variants === []) {
            Log::warning('Movie import source returned no playable video variants.', [
                'diagnostic_id' => $diagnosticId,
                'import_id' => $this->importId,
                'source' => $import->source,
                'source_host' => parse_url($referer, PHP_URL_HOST),
            ]);

            return 'No playable video files were found for this source.';
        }

        $ffmpegBinary = $this->mediaBinary('ffmpeg', $executableFinder);
        $ffprobeBinary = $this->mediaBinary('ffprobe', $executableFinder);

        foreach ($variants as $variantIndex => $variant) {
            $this->ensureImportIsRunning();
            $disk->delete($temporary);
            $import->update(['phase' => 'Checking stream', 'progress_percent' => 0, 'downloaded_bytes' => 0]);
            $url = $variant['url'] ?? '';
            if (! is_string($url) || ! str_starts_with($url, 'https://')) {
                Log::warning('Movie import skipped an invalid source variant.', [
                    'diagnostic_id' => $diagnosticId,
                    'import_id' => $this->importId,
                    'source' => $import->source,
                    'source_host' => is_string($url) ? parse_url($url, PHP_URL_HOST) : null,
                    'variant' => $variantIndex + 1,
                    'reason' => 'The stream URL must use HTTPS.',
                ]);

                continue;
            }

            $sourceDuration = (float) ($variant['duration'] ?? 0);
            $sourceProbeExitCode = null;
            $sourceProbeOutput = '';
            $sourceProbeError = '';
            if ($sourceDuration <= 0) {
                $sourceProbe = Process::timeout((int) config('movie_imports.timeouts.media_inspection_seconds', 45))->run([
                    $ffprobeBinary, '-v', 'error', '-headers', $this->mediaRequestHeaders($variant, $referer, $url),
                    '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1',
                    ...$this->httpsTlsOptions($url), '-i', $url,
                ]);
                $this->ensureImportIsRunning();
                $sourceDuration = $sourceProbe->successful() ? (float) trim($sourceProbe->output()) : 0;
                $sourceProbeExitCode = $sourceProbe->exitCode();
                $sourceProbeOutput = trim($sourceProbe->output());
                $sourceProbeError = trim($sourceProbe->errorOutput());
            }

            if ($sourceDuration < 1200) {
                Log::warning('Movie import source duration could not be verified.', [
                    'diagnostic_id' => $diagnosticId,
                    'import_id' => $this->importId,
                    'source' => $import->source,
                    'source_host' => parse_url($url, PHP_URL_HOST),
                    'variant' => $variantIndex + 1,
                    'duration_seconds' => $sourceDuration,
                    'probe_exit_code' => $sourceProbeExitCode,
                    'probe_output' => $this->sanitizeDiagnosticText($sourceProbeOutput),
                    'probe_error' => $this->sanitizeDiagnosticText($sourceProbeError),
                ]);
                $lastError = 'Source movie duration could not be verified.';

                continue;
            }

            $ffmpegCommand = [$ffmpegBinary, '-nostdin', '-y', '-loglevel', 'error', '-nostats', '-stats_period', '1', '-progress', 'pipe:1', '-rw_timeout', '30000000', '-headers', $this->mediaRequestHeaders($variant, $referer, $url)];
            if (($variant['format'] ?? null) === 'hls') {
                array_push($ffmpegCommand, '-allowed_extensions', 'ALL', '-f', 'hls');
            }
            $ffmpegCommand = [...$ffmpegCommand, ...$this->httpsTlsOptions($url)];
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
            $ffmpegErrorOutput = '';
            $process = null;
            $cancelled = false;
            $terminationSignal = defined('SIGTERM') ? (int) constant('SIGTERM') : 15;
            $process = Process::timeout(6800)->start($ffmpegCommand, function (string $type, string $output) use ($import, $sourceDuration, &$buffer, &$outTimeMicroseconds, &$downloadedBytes, &$lastSavedAt, &$ffmpegErrorOutput, &$process, &$cancelled, $terminationSignal): void {
                if (! $this->isImportRunning()) {
                    $cancelled = true;
                    if ($process instanceof InvokedProcess && $process->running()) {
                        $process->signal($terminationSignal);
                    }

                    return;
                }

                if ($type === 'err') {
                    $ffmpegErrorOutput = substr($ffmpegErrorOutput.$output, -8000);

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
                Log::warning('Movie import source exceeded the file size limit.', [
                    'diagnostic_id' => $diagnosticId,
                    'import_id' => $this->importId,
                    'source' => $import->source,
                    'source_host' => parse_url($url, PHP_URL_HOST),
                    'variant' => $variantIndex + 1,
                    'downloaded_bytes' => $bytes,
                ]);
                $lastError = 'The source version exceeded the 2 GB file limit.';

                continue;
            }

            if ($result->failed() || $bytes < 10_000_000) {
                $errorOutput = $this->sanitizeDiagnosticText(trim($result->errorOutput()));
                if ($errorOutput === '') {
                    $errorOutput = $this->sanitizeDiagnosticText(trim($ffmpegErrorOutput));
                }
                Log::warning('Movie import source attempt failed.', [
                    'diagnostic_id' => $diagnosticId,
                    'import_id' => $this->importId,
                    'source' => $import->source,
                    'source_host' => parse_url($url, PHP_URL_HOST),
                    'variant' => $variantIndex + 1,
                    'process_exit_code' => $result->exitCode(),
                    'downloaded_bytes' => $bytes,
                    'stderr' => $errorOutput,
                ]);
                $exitCode = $result->exitCode();
                $lastError = $errorOutput
                    ?: 'The source stream returned no usable data (FFmpeg exit code '.($exitCode ?? 'unknown').'; '.$bytes.' bytes received).';

                continue;
            }

            $import->update(['phase' => 'Verifying movie', 'progress_percent' => 96, 'downloaded_bytes' => $bytes]);

            $probe = Process::timeout((int) config('movie_imports.timeouts.media_inspection_seconds', 45))->run([
                $ffprobeBinary, '-v', 'error', '-show_entries', 'format=duration',
                '-of', 'default=noprint_wrappers=1:nokey=1', $disk->path($temporary),
            ]);
            $this->ensureImportIsRunning();
            $duration = (float) trim($probe->output());
            if ($probe->failed() || $duration < $sourceDuration * 0.98) {
                Log::warning('Movie import download failed duration verification.', [
                    'diagnostic_id' => $diagnosticId,
                    'import_id' => $this->importId,
                    'source' => $import->source,
                    'source_host' => parse_url($url, PHP_URL_HOST),
                    'variant' => $variantIndex + 1,
                    'expected_duration_seconds' => $sourceDuration,
                    'downloaded_duration_seconds' => $duration,
                    'probe_exit_code' => $probe->exitCode(),
                    'probe_error' => $this->sanitizeDiagnosticText(trim($probe->errorOutput())),
                ]);
                $lastError = 'Downloaded file ended before the source movie finished.';

                continue;
            }

            Log::info('Movie import source verified.', [
                'diagnostic_id' => $diagnosticId,
                'import_id' => $this->importId,
                'source' => $import->source,
                'source_host' => parse_url($url, PHP_URL_HOST),
                'variant' => $variantIndex + 1,
                'downloaded_bytes' => $bytes,
                'duration_seconds' => $duration,
            ]);

            return null;
        }

        return $lastError;
    }

    /** @param array<string, mixed> $variant */
    private function mediaRequestHeaders(array $variant, string $referer, string $mediaUrl): string
    {
        $headers = ['Referer: '.str_replace(["\r", "\n"], '', (string) ($variant['referer'] ?? $referer))];
        $userAgent = $variant['user_agent'] ?? null;
        if (is_string($userAgent) && $userAgent !== '' && ! str_contains($userAgent, "\r") && ! str_contains($userAgent, "\n")) {
            $headers[] = 'User-Agent: '.$userAgent;
        }

        $cookie = $variant['cookie'] ?? null;
        $mediaHost = parse_url($mediaUrl, PHP_URL_HOST);
        if (is_string($cookie) && $cookie !== '' && ($variant['cookie_host'] ?? null) === $mediaHost
            && ! str_contains($cookie, "\r") && ! str_contains($cookie, "\n")) {
            $headers[] = 'Cookie: '.$cookie;
        }

        return implode("\r\n", $headers)."\r\n";
    }

    private function isApprovedMediaUrl(string $url): bool
    {
        $parsed = parse_url($url);
        $host = is_array($parsed) ? strtolower((string) ($parsed['host'] ?? '')) : '';
        if (! is_array($parsed) || strtolower((string) ($parsed['scheme'] ?? '')) !== 'https'
            || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['port'])) {
            return false;
        }

        return collect(config('movie_imports.authorized_media_hosts', []))->contains(fn (string $allowedHost): bool => $host === strtolower($allowedHost) || str_ends_with($host, '.'.strtolower($allowedHost))
        );
    }

    private function mediaBinary(string $name, ExecutableFinder $executableFinder): string
    {
        [$configKey, $environmentName] = match ($name) {
            'ffmpeg' => ['services.ffmpeg_binary', 'FFMPEG_BINARY'],
            'ffprobe' => ['services.ffprobe_binary', 'FFPROBE_BINARY'],
            default => throw new RuntimeException('Unsupported movie media executable.'),
        };
        $configuredPath = config($configKey);
        $path = is_string($configuredPath) && $configuredPath !== ''
            ? $configuredPath
            : $executableFinder->find($name);

        if (! is_string($path) || ! is_file($path) || ! is_executable($path)) {
            $label = $name === 'ffmpeg' ? 'FFmpeg' : 'FFprobe';
            throw new RuntimeException($label.' is unavailable to PHP. Set '.$environmentName.' to its full server path.');
        }

        return $path;
    }

    /** @return array<int, string> */
    private function httpsTlsOptions(string $url): array
    {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            return [];
        }

        $options = ['-tls_verify', '1'];
        $caFile = config('services.ffmpeg_ca_file');
        if (is_string($caFile) && trim($caFile) !== '') {
            array_push($options, '-ca_file', $caFile);
        }

        return $options;
    }

    private function ensureImportIsRunning(): void
    {
        if (! $this->isImportRunning()) {
            throw new MovieImportCancelledException;
        }
    }

    private function isImportRunning(): bool
    {
        return MovieImport::query()->whereKey($this->importId)->where('status', 'running')->exists();
    }

    private function sanitizeDiagnosticText(string $message): string
    {
        $message = preg_replace('~https?://[^\s<>"\']+~i', '[URL]', $message) ?? $message;

        return mb_substr(trim($message), 0, 1000);
    }
}
