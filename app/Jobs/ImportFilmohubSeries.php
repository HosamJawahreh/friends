<?php

namespace App\Jobs;

use App\Exceptions\SeriesImportCancelledException;
use App\Models\Episode;
use App\Models\SeriesImport;
use App\Models\SeriesImportItem;
use App\Models\User;
use App\Notifications\NewSeriesAvailable;
use App\Support\FilmohubSeriesProvider;
use App\Support\FilmohubSubtitleProvider;
use App\Support\MediaResponseUrlValidator;
use App\Support\PrivatePosterManager;
use App\Support\SeriesPosterManager;
use App\Support\SubsourceSubtitleProvider;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

class ImportFilmohubSeries
{
    private const MAX_BYTES = 2_147_483_648;

    public function __construct(public int $importId) {}

    public function handle(
        FilmohubSeriesProvider $provider,
        MediaResponseUrlValidator $mediaValidator,
        FilmohubSubtitleProvider $subtitles,
        PrivatePosterManager $posters,
        SeriesPosterManager $seriesPosters,
        ?ExecutableFinder $executableFinder = null,
    ): void {
        $executableFinder ??= new ExecutableFinder;
        $claimed = SeriesImport::query()
            ->whereKey($this->importId)
            ->where('status', 'starting')
            ->where('process_id', getmypid())
            ->update(['status' => 'running', 'phase' => 'Preparing episodes', 'error' => null]);
        if ($claimed === 0) {
            return;
        }

        $import = SeriesImport::query()->with('series')->findOrFail($this->importId);
        $disk = Storage::disk('local');
        $temporaryDirectory = 'series/.imports/'.$import->getKey();
        $diagnosticId = (string) Str::uuid();

        try {
            try {
                $seriesPosters->ensure($import, true);
            } catch (RuntimeException $exception) {
                $metadata = $import->source_metadata ?? [];
                $metadata['poster_status'] = 'unavailable';
                $import->update(['source_metadata' => $metadata]);
                Log::warning('Filmohub series poster could not be saved.', [
                    'diagnostic_id' => $diagnosticId,
                    'import_id' => $this->importId,
                    'series_id' => $import->series_id,
                    'reason' => $exception->getMessage(),
                ]);
            }

            $disk->makeDirectory($temporaryDirectory);
            foreach ($import->items()->whereIn('status', ['queued', 'failed'])->orderBy('season_number')->orderBy('episode_number')->get() as $item) {
                $this->ensureImportIsRunning();
                try {
                    $this->importEpisode($import, $item, $provider, $mediaValidator, $subtitles, $posters, $executableFinder, $temporaryDirectory, $diagnosticId);
                } catch (SeriesImportCancelledException $exception) {
                    throw $exception;
                } catch (Throwable $exception) {
                    $error = $this->sanitizeDiagnosticText($exception->getMessage());
                    $disk->delete(sprintf('%s/S%02dE%02d.partial.mp4', $temporaryDirectory, $item->season_number, $item->episode_number));
                    $item->update([
                        'status' => 'failed',
                        'phase' => 'Failed',
                        'error' => mb_substr($error, 0, 700),
                    ]);
                    Log::notice('Filmohub episode could not be finalized.', [
                        'diagnostic_id' => $diagnosticId,
                        'import_id' => $this->importId,
                        'season' => $item->season_number,
                        'episode' => $item->episode_number,
                        'reason' => $error,
                    ]);
                }
                $this->updateBatchProgress($import);
            }

            $this->finish($import);
        } catch (SeriesImportCancelledException) {
            $import->items()->whereIn('status', ['queued', 'running'])->update([
                'status' => 'cancelled',
                'phase' => 'Canceled',
            ]);
        } catch (Throwable $exception) {
            $error = $this->sanitizeDiagnosticText($exception->getMessage());
            Log::error('Series import process failed.', [
                'diagnostic_id' => $diagnosticId,
                'import_id' => $this->importId,
                'exception' => $exception::class,
                'error' => $error,
            ]);
            $import->update([
                'status' => $import->items()->whereIn('status', ['complete', 'skipped'])->exists() ? 'partial' : 'failed',
                'phase' => 'Failed',
                'error' => mb_substr($error, 0, 700).' (Diagnostic reference: '.$diagnosticId.')',
            ]);
            $import->items()->where('status', 'running')->update([
                'status' => 'failed',
                'phase' => 'Failed',
                'error' => mb_substr($error, 0, 700),
            ]);
        } finally {
            $disk->deleteDirectory($temporaryDirectory);
        }
    }

    private function importEpisode(
        SeriesImport $import,
        SeriesImportItem $item,
        FilmohubSeriesProvider $provider,
        MediaResponseUrlValidator $mediaValidator,
        FilmohubSubtitleProvider $subtitles,
        PrivatePosterManager $posters,
        ExecutableFinder $executableFinder,
        string $temporaryDirectory,
        string $diagnosticId,
    ): void {
        $existingEpisode = $import->series->episodes()
            ->where('season_number', $item->season_number)
            ->where('episode_number', $item->episode_number)
            ->first();

        if (($item->source_metadata['subtitle_only_retry'] ?? false) === true) {
            if ($existingEpisode === null || ! $existingEpisode->is_available
                || ! Storage::disk('local')->exists($existingEpisode->disk_path)) {
                throw new RuntimeException('The completed episode file is unavailable; the subtitle-only retry was canceled.');
            }

            $this->retryEpisodeSubtitlesOnly($import, $item, $existingEpisode, $subtitles);

            return;
        }

        if ($existingEpisode?->is_available && Storage::disk('local')->exists($existingEpisode->disk_path)) {
            $item->update(['status' => 'skipped', 'phase' => 'Already in library', 'progress_percent' => 100]);

            return;
        }

        $item->update([
            'status' => 'running',
            'phase' => 'Resolving source',
            'progress_percent' => 0,
            'downloaded_bytes' => 0,
            'total_bytes' => null,
            'error' => null,
        ]);
        $import->update([
            'phase' => sprintf('Season %02d · Episode %02d', $item->season_number, $item->episode_number),
            'current_season_number' => $item->season_number,
            'current_episode_number' => $item->episode_number,
            'downloaded_bytes' => 0,
            'total_bytes' => null,
        ]);

        $temporaryPath = sprintf('%s/S%02dE%02d.partial.mp4', $temporaryDirectory, $item->season_number, $item->episode_number);
        $lastError = 'The selected episode could not be downloaded.';
        $completed = false;

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->ensureImportIsRunning();
            Storage::disk('local')->delete($temporaryPath);

            try {
                $resolved = $provider->resolveEpisode($import->source_url, $item->season_number, $item->episode_number);
                $variant = $mediaValidator->validate([
                    'provider' => 'Filmohub',
                    'url' => $resolved['url'],
                    'quality' => '720p',
                    'filename' => $resolved['filename'],
                    'referer' => $resolved['referer'],
                ], $resolved['referer'], config('movie_imports.filmohub_media_hosts', []), true, $this->importId);
                $item->update([
                    'phase' => 'Downloading 720p',
                    'total_bytes' => $variant['content_length'] ?? null,
                    'source_metadata' => [
                        'selected_quality' => '720p',
                        'selected_server' => $variant['server'] ?? null,
                        'source_bytes' => $variant['content_length'] ?? null,
                        'selected_filename' => $variant['filename'] ?? $resolved['filename'],
                    ],
                ]);
                $import->update(['total_bytes' => $variant['content_length'] ?? null]);
                $this->downloadEpisode($import, $item, $variant, $temporaryPath, $executableFinder);
                $completed = true;

                break;
            } catch (SeriesImportCancelledException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                $lastError = $this->sanitizeDiagnosticText($exception->getMessage());
                Log::notice('Filmohub episode download attempt failed.', [
                    'diagnostic_id' => $diagnosticId,
                    'import_id' => $this->importId,
                    'season' => $item->season_number,
                    'episode' => $item->episode_number,
                    'attempt' => $attempt,
                    'reason' => $lastError,
                ]);
            }
        }

        if (! $completed) {
            Storage::disk('local')->delete($temporaryPath);
            $item->update([
                'status' => 'failed',
                'phase' => 'Failed',
                'error' => mb_substr($lastError, 0, 700),
            ]);

            return;
        }

        $this->ensureImportIsRunning();
        $filename = $this->episodeFilename($import, $item);
        $directory = 'series/'.$import->series->slug.'/Season '.sprintf('%02d', $item->season_number);
        $destination = $directory.'/'.$filename;
        $subtitleTarget = $directory.'/'.pathinfo($filename, PATHINFO_FILENAME);
        $disk = Storage::disk('local');
        $disk->makeDirectory($directory);
        if ($disk->exists($destination) && ! $disk->delete($destination)) {
            throw new RuntimeException('The stale episode file could not be replaced in the library.');
        }
        if (! $disk->move($temporaryPath, $destination)) {
            throw new RuntimeException('The verified episode could not be saved to the library. Check private storage permissions and free disk space.');
        }

        $originalLanguage = is_string($import->source_metadata['original_language'] ?? null)
            ? strtolower($import->source_metadata['original_language'])
            : null;
        $subtitle = ['path' => null, 'status' => 'unavailable'];
        try {
            if (in_array($originalLanguage, ['ar', 'ara'], true)) {
                $subtitle = ['path' => null, 'status' => 'skipped_arabic_source'];
            } else {
                $subtitle = $subtitles->downloadBestMatch(
                    $import->title,
                    is_int($import->source_metadata['year'] ?? null) ? $import->source_metadata['year'] : null,
                    is_string($import->source_metadata['imdb_id'] ?? null) ? $import->source_metadata['imdb_id'] : null,
                    $item->season_number,
                    $item->episode_number,
                    $subtitleTarget,
                    is_string($item->source_metadata['selected_filename'] ?? null)
                        ? $item->source_metadata['selected_filename']
                        : null,
                );
            }
            $this->ensureImportIsRunning();
            $episode = $import->series->episodes()->updateOrCreate(
                ['season_number' => $item->season_number, 'episode_number' => $item->episode_number],
                [
                    'title' => $item->title,
                    'filename' => $filename,
                    'disk_path' => $destination,
                    'subtitle_path' => $subtitle['path'],
                    'subtitle_language' => $subtitle['path'] === null ? null : 'ar',
                    'is_available' => true,
                ],
            );
        } catch (Throwable $exception) {
            $disk->delete(array_filter([$destination, $subtitle['path']]));
            throw $exception;
        }

        try {
            $poster = $posters->ensure($destination, [
                'type' => 'episode',
                'title' => $episode->title,
                'season_number' => $episode->season_number,
                'episode_number' => $episode->episode_number,
            ]);
            if ($poster['error'] !== null) {
                Log::notice('Imported series episode was saved without a generated poster.', [
                    'episode_id' => $episode->id,
                    'series_id' => $import->series_id,
                    'error' => $poster['error'],
                ]);
            }
        } catch (Throwable $exception) {
            Log::notice('Imported series episode was saved without a generated poster.', [
                'episode_id' => $episode->id,
                'series_id' => $import->series_id,
                'exception' => $exception::class,
            ]);
        }

        $itemSourceMetadata = $item->source_metadata ?? [];
        if (is_array($subtitle['metadata'] ?? null)) {
            $itemSourceMetadata['subtitle_metadata'] = $subtitle['metadata'];
        } else {
            unset($itemSourceMetadata['subtitle_metadata']);
        }
        $item->update([
            'status' => 'complete',
            'phase' => 'Complete',
            'progress_percent' => 100,
            'downloaded_bytes' => $disk->size($destination),
            'subtitle_status' => $subtitle['status'],
            'source_metadata' => $itemSourceMetadata,
            'error' => null,
        ]);
    }

    private function retryEpisodeSubtitlesOnly(
        SeriesImport $import,
        SeriesImportItem $item,
        Episode $episode,
        FilmohubSubtitleProvider $subtitles,
    ): void {
        $this->ensureImportIsRunning();
        $item->update([
            'status' => 'running',
            'phase' => 'Retrying Arabic subtitles',
            'progress_percent' => 0,
            'error' => null,
        ]);
        $import->update([
            'phase' => sprintf('Season %02d · Episode %02d', $item->season_number, $item->episode_number),
            'current_season_number' => $item->season_number,
            'current_episode_number' => $item->episode_number,
        ]);

        $originalLanguage = is_string($import->source_metadata['original_language'] ?? null)
            ? strtolower($import->source_metadata['original_language'])
            : null;
        $subtitle = in_array($originalLanguage, ['ar', 'ara'], true)
            ? ['path' => null, 'status' => 'skipped_arabic_source']
            : $subtitles->downloadBestMatch(
                $import->title,
                is_int($import->source_metadata['year'] ?? null) ? $import->source_metadata['year'] : null,
                is_string($import->source_metadata['imdb_id'] ?? null) ? $import->source_metadata['imdb_id'] : null,
                $item->season_number,
                $item->episode_number,
                dirname($episode->disk_path).'/'.pathinfo($episode->disk_path, PATHINFO_FILENAME),
                is_string($item->source_metadata['selected_filename'] ?? null)
                    ? $item->source_metadata['selected_filename']
                    : null,
                true,
            );

        $this->ensureImportIsRunning();
        if ($subtitle['path'] !== null) {
            $episode->update([
                'subtitle_path' => $subtitle['path'],
                'subtitle_language' => 'ar',
            ]);
        }

        $sourceMetadata = $item->source_metadata ?? [];
        unset($sourceMetadata['subtitle_only_retry'], $sourceMetadata['subtitle_auto_retry_in_progress']);
        $sourceMetadata['subtitle_auto_retry_attempted'] = true;
        if (is_array($subtitle['metadata'] ?? null)) {
            $sourceMetadata['subtitle_metadata'] = $subtitle['metadata'];
        } else {
            unset($sourceMetadata['subtitle_metadata']);
        }
        $item->update([
            'status' => 'complete',
            'phase' => 'Complete',
            'progress_percent' => 100,
            'subtitle_status' => $subtitle['status'],
            'source_metadata' => $sourceMetadata,
            'error' => null,
        ]);
    }

    /** @param array<string, mixed> $variant */
    private function downloadEpisode(
        SeriesImport $import,
        SeriesImportItem $item,
        array $variant,
        string $temporaryPath,
        ExecutableFinder $executableFinder,
    ): void {
        $ffmpeg = $this->mediaBinary('ffmpeg', $executableFinder);
        $ffprobe = $this->mediaBinary('ffprobe', $executableFinder);
        $url = (string) $variant['url'];
        $referer = (string) ($variant['referer'] ?? $import->source_url);
        $headers = 'Referer: '.str_replace(["\r", "\n"], '', $referer)."\r\n";
        $sourceProbe = Process::timeout(180)->run([
            $ffprobe, '-v', 'error', '-rw_timeout', '30000000',
            '-headers', $headers,
            '-show_entries', 'format=duration:stream=index,codec_type,codec_name,profile,pix_fmt,width,height:stream_tags=language,title',
            '-of', 'json', ...$this->httpsTlsOptions($url), '-i', $url,
        ]);
        $this->ensureImportIsRunning();
        $probeData = $sourceProbe->successful() ? json_decode($sourceProbe->output(), true) : null;
        if (! is_array($probeData)) {
            throw new RuntimeException('FFprobe could not inspect the selected episode.');
        }

        $duration = (float) ($probeData['format']['duration'] ?? 0);
        $streams = is_array($probeData['streams'] ?? null) ? $probeData['streams'] : [];
        $video = collect($streams)->first(fn (array $stream): bool => ($stream['codec_type'] ?? null) === 'video');
        $audio = $this->originalAudioStream($streams);
        if ($duration < 600 || ! is_array($video) || ! is_array($audio)) {
            throw new RuntimeException('The selected episode duration, video, or original audio could not be verified.');
        }

        $command = [
            $ffmpeg, '-nostdin', '-y', '-loglevel', 'error', '-nostats',
            '-stats_period', '1', '-progress', 'pipe:1', '-rw_timeout', '30000000',
            '-headers', $headers, ...$this->httpsTlsOptions($url),
            '-i', $url,
            '-map', '0:'.(int) $video['index'],
            '-map', '0:'.(int) $audio['index'],
            '-sn', '-dn',
        ];
        $pixelFormat = mb_strtolower((string) ($video['pix_fmt'] ?? ''));
        $width = (int) ($video['width'] ?? 0);
        $height = (int) ($video['height'] ?? 0);
        $compatibleH264 = ($video['codec_name'] ?? null) === 'h264'
            && in_array($pixelFormat, ['yuv420p', 'yuvj420p'], true)
            && ($width === 0 || $width % 2 === 0)
            && ($height === 0 || $height % 2 === 0);
        if ($compatibleH264) {
            array_push($command, '-c:v', 'copy');
        } else {
            array_push(
                $command,
                '-vf',
                'scale=trunc(iw/2)*2:trunc(ih/2)*2:flags=lanczos,format=yuv420p,setsar=1',
                '-c:v',
                'libx264',
                '-preset',
                'veryfast',
                '-crf',
                '22',
                '-pix_fmt',
                'yuv420p',
                '-threads',
                '1',
                '-max_muxing_queue_size',
                '2048',
            );
        }
        array_push($command, '-c:a', 'aac', '-b:a', '192k', '-movflags', '+faststart', '-fs', (string) self::MAX_BYTES, Storage::disk('local')->path($temporaryPath));

        $buffer = '';
        $outTimeMicroseconds = 0;
        $downloadedBytes = 0;
        $lastSavedAt = 0.0;
        $ffmpegErrorOutput = '';
        $process = null;
        $cancelled = false;
        $terminationSignal = defined('SIGTERM') ? (int) constant('SIGTERM') : 15;
        $process = Process::timeout(18_000)->start($command, function (string $type, string $output) use (
            $import,
            $item,
            $duration,
            &$buffer,
            &$outTimeMicroseconds,
            &$downloadedBytes,
            &$lastSavedAt,
            &$ffmpegErrorOutput,
            &$process,
            &$cancelled,
            $terminationSignal,
        ): void {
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

                    $percent = min(94, (int) floor(($outTimeMicroseconds / 1_000_000) / $duration * 94));
                    $item->update([
                        'progress_percent' => max(0, $percent),
                        'downloaded_bytes' => $downloadedBytes,
                    ]);
                    $import->update([
                        'progress_percent' => $this->aggregateProgress($import, $item, $percent),
                        'downloaded_bytes' => $downloadedBytes,
                    ]);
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
            throw new SeriesImportCancelledException;
        }

        $disk = Storage::disk('local');
        $bytes = $disk->exists($temporaryPath) ? $disk->size($temporaryPath) : 0;
        if ($bytes >= self::MAX_BYTES) {
            throw new RuntimeException('The selected episode reached the 2 GB file limit.');
        }
        if ($result->failed() || $bytes < 10_000_000) {
            $errorOutput = $this->sanitizeDiagnosticText(trim($result->errorOutput()));
            if ($errorOutput === '') {
                $errorOutput = $this->sanitizeDiagnosticText(trim($ffmpegErrorOutput));
            }

            $exitCode = $result->exitCode();
            $failureDetails = 'FFmpeg exited with code '.($exitCode ?? 'unknown')
                .' after writing '.$bytes.' bytes.';
            throw new RuntimeException($errorOutput !== ''
                ? $failureDetails.' '.$errorOutput
                : $failureDetails);
        }

        $item->update([
            'phase' => 'Verifying MP4',
            'progress_percent' => 96,
            'downloaded_bytes' => $bytes,
            'total_bytes' => $bytes,
        ]);
        $verification = Process::timeout(120)->run([
            $ffprobe, '-v', 'error',
            '-show_entries', 'format=duration:stream=codec_type,codec_name',
            '-of', 'json', $disk->path($temporaryPath),
        ]);
        $this->ensureImportIsRunning();
        $verified = $verification->successful() ? json_decode($verification->output(), true) : null;
        $outputStreams = is_array($verified['streams'] ?? null) ? $verified['streams'] : [];
        $outputDuration = (float) ($verified['format']['duration'] ?? 0);
        $hasVideo = collect($outputStreams)->contains(fn (array $stream): bool => ($stream['codec_type'] ?? null) === 'video'
            && ($stream['codec_name'] ?? null) === 'h264');
        $hasAudio = collect($outputStreams)->contains(fn (array $stream): bool => ($stream['codec_type'] ?? null) === 'audio'
            && ($stream['codec_name'] ?? null) === 'aac');
        $hasSubtitles = collect($outputStreams)->contains(fn (array $stream): bool => ($stream['codec_type'] ?? null) === 'subtitle');
        if (! is_array($verified) || $outputDuration < $duration * 0.98 || ! $hasVideo || ! $hasAudio || $hasSubtitles) {
            throw new RuntimeException('The finalized MP4 failed duration, codec, or embedded-subtitle verification.');
        }
    }

    /** @param list<array<string, mixed>> $streams
     * @return array<string, mixed>|null
     */
    private function originalAudioStream(array $streams): ?array
    {
        $audioStreams = array_values(array_filter($streams, fn (array $stream): bool => ($stream['codec_type'] ?? null) === 'audio'));
        $audioStreams = array_values(array_filter($audioStreams, function (array $stream): bool {
            $language = mb_strtolower((string) ($stream['tags']['language'] ?? ''));
            $title = mb_strtolower((string) ($stream['tags']['title'] ?? ''));

            return ! in_array($language, ['fa', 'fas', 'per', 'fa-ir'], true)
                && ! preg_match('/persian|farsi/i', $title);
        }));
        usort($audioStreams, static function (array $left, array $right): int {
            $preferred = static fn (array $stream): int => in_array(
                mb_strtolower((string) ($stream['tags']['language'] ?? '')),
                ['en', 'eng'],
                true,
            ) ? 1 : 0;

            return $preferred($right) <=> $preferred($left);
        });

        return $audioStreams[0] ?? null;
    }

    private function updateBatchProgress(SeriesImport $import): void
    {
        $completed = $import->items()->whereIn('status', ['complete', 'skipped'])->count();
        $import->update([
            'completed_episodes' => $completed,
            'progress_percent' => (int) floor($completed / max(1, $import->total_episodes) * 100),
        ]);
    }

    private function finish(SeriesImport $import): void
    {
        $completed = $import->items()->whereIn('status', ['complete', 'skipped'])->count();
        $failed = $import->items()->where('status', 'failed')->count();
        $status = $failed === 0 ? 'complete' : ($completed > 0 ? 'partial' : 'failed');
        $sourceMetadata = $import->source_metadata ?? [];
        $shouldNotifyUsers = $status === 'complete'
            && ! isset($sourceMetadata['new_series_notification_sent_at']);
        if ($shouldNotifyUsers) {
            $sourceMetadata['new_series_notification_sent_at'] = now()->toIso8601String();
        }

        $attributes = [
            'status' => $status,
            'phase' => match ($status) {
                'complete' => 'Complete',
                'partial' => 'Partially complete',
                default => 'Failed',
            },
            'completed_episodes' => $completed,
            'progress_percent' => (int) floor($completed / max(1, $import->total_episodes) * 100),
            'error' => $failed > 0 ? $failed.' episode(s) failed. Retry the failed episodes to continue.' : null,
        ];
        if ($shouldNotifyUsers) {
            $attributes['source_metadata'] = $sourceMetadata;
        }
        $import->update($attributes);

        if ($shouldNotifyUsers) {
            User::query()->whereNotNull('email')->each(function (User $user) use ($import): void {
                try {
                    $user->notify((new NewSeriesAvailable($import->series))->afterCommit());
                } catch (Throwable $exception) {
                    Log::error('A new-series notification could not be queued.', [
                        'import_id' => $import->getKey(),
                        'series_id' => $import->series_id,
                        'user_id' => $user->getKey(),
                        'exception' => $exception::class,
                    ]);
                }
            });
        }

        $import->items()
            ->where('status', 'complete')
            ->whereIn('subtitle_status', SeriesImport::RETRYABLE_SUBTITLE_STATUSES)
            ->orderBy('id')
            ->chunkById(100, function ($items): void {
                foreach ($items as $item) {
                    $sourceMetadata = $item->source_metadata ?? [];
                    if (isset($sourceMetadata['subtitle_auto_retry_after'])
                        || ($sourceMetadata['subtitle_auto_retry_attempted'] ?? false) === true) {
                        continue;
                    }

                    $sourceMetadata['subtitle_auto_retry_after'] = now()
                        ->addHours(SubsourceSubtitleProvider::CACHE_HOURS)
                        ->toIso8601String();
                    $item->update(['source_metadata' => $sourceMetadata]);
                }
            });
    }

    private function aggregateProgress(SeriesImport $import, SeriesImportItem $item, int $itemProgress): int
    {
        $completed = $import->items()->whereIn('status', ['complete', 'skipped'])->count();

        return (int) floor(($completed + ($itemProgress / 100)) / max(1, $import->total_episodes) * 100);
    }

    private function episodeFilename(SeriesImport $import, SeriesImportItem $item): string
    {
        $safeTitle = preg_replace('/[^\p{L}\p{N}._-]+/u', '.', trim($import->title)) ?: 'Series';

        return sprintf('%s.S%02dE%02d.720p.Filmohub.mp4', mb_substr($safeTitle, 0, 100), $item->season_number, $item->episode_number);
    }

    private function mediaBinary(string $name, ExecutableFinder $executableFinder): string
    {
        [$configKey, $environmentName] = match ($name) {
            'ffmpeg' => ['services.ffmpeg_binary', 'FFMPEG_BINARY'],
            'ffprobe' => ['services.ffprobe_binary', 'FFPROBE_BINARY'],
            default => throw new RuntimeException('Unsupported media executable.'),
        };
        $configuredPath = config($configKey);
        $path = is_string($configuredPath) && $configuredPath !== ''
            ? $configuredPath
            : $executableFinder->find($name);

        if (! is_string($path) || ! is_file($path) || ! is_executable($path)) {
            throw new RuntimeException(($name === 'ffmpeg' ? 'FFmpeg' : 'FFprobe').' is unavailable to PHP. Set '.$environmentName.' to its full server path.');
        }

        return $path;
    }

    /** @return list<string> */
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
            throw new SeriesImportCancelledException;
        }
    }

    private function isImportRunning(): bool
    {
        return SeriesImport::query()->whereKey($this->importId)->where('status', 'running')->exists();
    }

    private function sanitizeDiagnosticText(string $message): string
    {
        $message = preg_replace('~https?://[^\s<>"\']+~i', '[URL]', $message) ?? $message;

        return mb_substr(trim($message), 0, 1000);
    }
}
