<?php

namespace App\Console\Commands;

use App\Models\Movie;
use App\Support\PrivateMediaLibrary;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

#[Signature('friends:prepare-movies {--movie= : Prepare one movie by ID}')]
#[Description('Inspect private movies and convert unsupported codecs to browser-compatible H.264/AAC MP4')]
class FriendsPrepareMovies extends Command
{
    public function handle(ExecutableFinder $executableFinder, PrivateMediaLibrary $mediaLibrary): int
    {
        $configuredFfmpeg = config('services.ffmpeg_binary');
        $ffmpeg = is_string($configuredFfmpeg) && $configuredFfmpeg !== ''
            ? $configuredFfmpeg
            : $executableFinder->find('ffmpeg');
        $ffprobe = $executableFinder->find('ffprobe');

        if (! is_string($ffmpeg) || ! is_file($ffmpeg) || ! is_executable($ffmpeg)) {
            $this->components->error('FFmpeg is unavailable. Set FFMPEG_BINARY in .env or install FFmpeg.');

            return self::FAILURE;
        }

        if (! is_string($ffprobe) || ! is_file($ffprobe) || ! is_executable($ffprobe)) {
            $this->components->error('FFprobe is unavailable. FFmpeg and FFprobe must be installed together.');

            return self::FAILURE;
        }

        $movieId = $this->option('movie');
        $movies = Movie::query()
            ->where('is_available', true)
            ->when($movieId !== null, fn ($query) => $query->whereKey((int) $movieId))
            ->orderBy('title')
            ->get();

        if ($movies->isEmpty()) {
            $this->components->warn('No available movie matched the request.');

            return self::SUCCESS;
        }

        $prepared = 0;
        $alreadyCompatible = 0;
        $failed = 0;

        foreach ($movies as $movie) {
            $absolutePath = $mediaLibrary->path($movie->disk_path);

            if ($absolutePath === null || ! is_file($absolutePath) || ! is_readable($absolutePath)) {
                $this->components->error("{$movie->title}: private MP4 file is missing.");
                $failed++;

                continue;
            }

            try {
                $streams = $this->probe($ffprobe, $absolutePath);
                $video = collect($streams)->firstWhere('codec_type', 'video');
                $audio = collect($streams)->firstWhere('codec_type', 'audio');
                $videoCodec = strtolower((string) ($video['codec_name'] ?? ''));
                $audioCodec = $audio === null ? null : strtolower((string) ($audio['codec_name'] ?? ''));
                $needsVideoConversion = $videoCodec !== 'h264';
                $needsAudioConversion = $audio !== null && ! in_array($audioCodec, ['aac', 'mp3'], true);

                $videoLabel = $videoCodec !== '' ? $videoCodec : 'unknown';
                $audioLabel = $audioCodec ?? 'none';
                $this->line("{$movie->title}: video={$videoLabel}, audio={$audioLabel}");

                $needsFastStart = $videoCodec === 'h264'
                    && ($audioCodec === null || in_array($audioCodec, ['aac', 'mp3'], true));

                if (! $needsVideoConversion && ! $needsAudioConversion && ! $needsFastStart) {
                    $this->components->info("{$movie->title}: browser-compatible.");
                    $alreadyCompatible++;

                    continue;
                }

                $this->prepare($ffmpeg, $absolutePath, $needsVideoConversion, $needsAudioConversion);
                $newSize = filesize($absolutePath);
                $movie->update([
                    'file_size_bytes' => $newSize === false ? $movie->file_size_bytes : $newSize,
                ]);
                $this->components->success("{$movie->title}: converted and moved into place.");
                $prepared++;
            } catch (RuntimeException|ProcessFailedException $exception) {
                $this->components->error("{$movie->title}: {$exception->getMessage()}");
                $failed++;
            }
        }

        $this->newLine();
        $this->components->info("Prepared {$prepared}, already compatible {$alreadyCompatible}, failed {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function probe(string $ffprobe, string $videoPath): array
    {
        $process = new Process([
            $ffprobe,
            '-v',
            'error',
            '-select_streams',
            'v:0',
            '-show_entries',
            'stream=codec_type,codec_name',
            '-of',
            'json',
            $videoPath,
        ]);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new ProcessFailedException($process);
        }

        $videoData = json_decode($process->getOutput(), true);

        $audioProcess = new Process([
            $ffprobe,
            '-v',
            'error',
            '-select_streams',
            'a:0',
            '-show_entries',
            'stream=codec_type,codec_name',
            '-of',
            'json',
            $videoPath,
        ]);
        $audioProcess->setTimeout(120);
        $audioProcess->run();

        if (! $audioProcess->isSuccessful()) {
            throw new ProcessFailedException($audioProcess);
        }

        $audioData = json_decode($audioProcess->getOutput(), true);

        return [
            ...(is_array($videoData['streams'] ?? null) ? $videoData['streams'] : []),
            ...(is_array($audioData['streams'] ?? null) ? $audioData['streams'] : []),
        ];
    }

    private function prepare(string $ffmpeg, string $videoPath, bool $needsVideoConversion, bool $needsAudioConversion): void
    {
        $directory = dirname($videoPath);
        $temporaryPath = tempnam($directory, '.friends-browser-');

        if ($temporaryPath === false) {
            throw new RuntimeException('Unable to create a temporary browser-compatible MP4.');
        }

        $temporaryMp4 = $temporaryPath.'.mp4';
        rename($temporaryPath, $temporaryMp4);

        $arguments = [
            $ffmpeg,
            '-hide_banner',
            '-loglevel',
            'error',
            '-nostdin',
            '-y',
            '-i',
            $videoPath,
            '-map',
            '0:v:0',
            '-map',
            '0:a?',
            '-sn',
            '-dn',
        ];

        if ($needsVideoConversion) {
            $arguments = [
                ...$arguments,
                '-c:v',
                'libx264',
                '-preset',
                'veryfast',
                '-crf',
                '23',
                '-pix_fmt',
                'yuv420p',
            ];
        } else {
            $arguments = [...$arguments, '-c:v', 'copy'];
        }

        if ($needsAudioConversion) {
            $arguments = [...$arguments, '-c:a', 'aac', '-b:a', '192k'];
        } else {
            $arguments = [...$arguments, '-c:a', 'copy'];
        }

        $arguments = [
            ...$arguments,
            '-movflags',
            '+faststart',
            $temporaryMp4,
        ];

        $process = new Process($arguments);
        $process->setTimeout(21600);
        $process->run();

        if (! $process->isSuccessful()) {
            if (is_file($temporaryMp4)) {
                unlink($temporaryMp4);
            }

            throw new ProcessFailedException($process);
        }

        if (! is_file($temporaryMp4) || filesize($temporaryMp4) === 0) {
            throw new RuntimeException('FFmpeg did not create a valid browser-compatible MP4.');
        }

        if (! rename($temporaryMp4, $videoPath)) {
            if (is_file($temporaryMp4)) {
                unlink($temporaryMp4);
            }

            throw new RuntimeException('Unable to replace the private movie with the browser-compatible MP4.');
        }
    }
}
