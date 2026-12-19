<?php

namespace App\Support;

use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class EpisodePosterGenerator
{
    private const FRAME_FILTER = 'crop=trunc(iw*5/6/2)*2:trunc(ih*5/6/2)*2:trunc(iw/12/2)*2:0,scale=960:540:force_original_aspect_ratio=increase,crop=960:540';

    public function generate(string $ffmpegBinary, string $videoPath, string $posterPath): ?string
    {
        if (is_file($posterPath)) {
            return null;
        }

        $temporaryPath = tempnam(dirname($posterPath), '.friends-poster-');

        if ($temporaryPath === false) {
            return 'Unable to create a temporary cover image.';
        }

        $process = new Process([
            $ffmpegBinary,
            '-hide_banner',
            '-loglevel',
            'error',
            '-nostdin',
            '-y',
            '-ss',
            '00:02:00',
            '-i',
            $videoPath,
            '-frames:v',
            '1',
            '-vf',
            self::FRAME_FILTER,
            '-an',
            '-sn',
            '-c:v',
            'libwebp',
            '-quality',
            '82',
            '-compression_level',
            '6',
            '-f',
            'webp',
            $temporaryPath,
        ]);
        $process->setTimeout(120);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            $cleanupError = $this->discardTemporaryFile($temporaryPath);

            return 'FFmpeg timed out while generating the cover image.'.($cleanupError === null ? '' : ' '.$cleanupError);
        } catch (ProcessStartFailedException) {
            $cleanupError = $this->discardTemporaryFile($temporaryPath);

            return 'FFmpeg could not be started.'.($cleanupError === null ? '' : ' '.$cleanupError);
        }

        $temporarySize = is_file($temporaryPath) ? filesize($temporaryPath) : false;

        if (! $process->isSuccessful() || $temporarySize === false || $temporarySize === 0) {
            $error = trim($process->getErrorOutput());
            $cleanupError = $this->discardTemporaryFile($temporaryPath);
            $error = $error !== '' ? $error : 'FFmpeg did not create a cover image.';

            return trim($error.($cleanupError === null ? '' : ' '.$cleanupError));
        }

        if (is_file($posterPath)) {
            return $this->discardTemporaryFile($temporaryPath);

        }

        if (! rename($temporaryPath, $posterPath)) {
            $cleanupError = $this->discardTemporaryFile($temporaryPath);

            return 'Unable to save the generated cover image.'.($cleanupError === null ? '' : ' '.$cleanupError);
        }

        return null;
    }

    private function discardTemporaryFile(string $path): ?string
    {
        if (is_file($path) && ! unlink($path)) {
            return 'Unable to remove the temporary cover image.';
        }

        return null;
    }
}
