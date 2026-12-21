<?php

namespace App\Support;

use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class EpisodePosterGenerator
{
    private const FRAME_FILTER = 'scale=1280:720:force_original_aspect_ratio=increase,crop=1280:720,setsar=1';

    public function generate(string $ffmpegBinary, string $videoPath, string $posterPath, bool $overwriteExisting = false, bool $portrait = false): ?string
    {
        if (! $overwriteExisting && $this->isWebp($posterPath)) {
            return null;
        }

        $temporaryPath = tempnam(dirname($posterPath), '.friends-poster-');

        if ($temporaryPath === false) {
            return 'Unable to create a temporary poster image.';
        }

        $process = new Process([
            $ffmpegBinary,
            '-hide_banner',
            '-loglevel',
            'error',
            '-nostdin',
            '-y',
            '-ss',
            '00:01:00',
            '-i',
            $videoPath,
            '-map',
            '0:V:0',
            '-frames:v',
            '1',
            '-vf',
            $portrait
                ? 'scale=800:1200:force_original_aspect_ratio=increase,crop=800:1200,setsar=1'
                : self::FRAME_FILTER,
            '-an',
            '-sn',
            '-dn',
            '-c:v',
            'libwebp',
            '-quality',
            '85',
            '-compression_level',
            '6',
            '-f',
            'webp',
            $temporaryPath,
        ]);
        $process->setTimeout(90);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            $cleanupError = $this->discardTemporaryFile($temporaryPath);

            return 'FFmpeg timed out while generating a poster.'.($cleanupError === null ? '' : ' '.$cleanupError);
        } catch (ProcessStartFailedException) {
            $cleanupError = $this->discardTemporaryFile($temporaryPath);

            return 'FFmpeg could not be started.'.($cleanupError === null ? '' : ' '.$cleanupError);
        }

        if (! $process->isSuccessful() || ! $this->isWebp($temporaryPath)) {
            $error = trim($process->getErrorOutput());
            $cleanupError = $this->discardTemporaryFile($temporaryPath);
            $error = $error !== '' ? $error : 'FFmpeg did not create a valid WebP poster.';

            return trim($error.($cleanupError === null ? '' : ' '.$cleanupError));
        }

        if (! rename($temporaryPath, $posterPath)) {
            $cleanupError = $this->discardTemporaryFile($temporaryPath);

            return 'Unable to save the generated poster.'.($cleanupError === null ? '' : ' '.$cleanupError);
        }

        return null;
    }

    private function isWebp(string $path): bool
    {
        return WebpImageValidator::isValidFile($path);
    }

    private function discardTemporaryFile(string $path): ?string
    {
        if (is_file($path) && ! unlink($path)) {
            return 'Unable to remove the temporary poster image.';
        }

        return null;
    }
}
