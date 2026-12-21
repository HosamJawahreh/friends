<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;

class PrivatePosterManager
{
    public function __construct(
        private PrivatePosterSidecar $sidecars,
        private Mp4EmbeddedCoverExtractor $embeddedCoverExtractor,
        private EpisodePosterGenerator $frameGenerator,
        private PosterArtworkGenerator $artworkGenerator,
        private PrivateMediaLibrary $mediaLibrary,
        private ExecutableFinder $executableFinder,
    ) {}

    /**
     * @param  array{type: 'episode'|'movie', title: string, season_number?: int, episode_number?: int}  $details
     * @return array{path: string|null, source: 'existing'|'embedded'|'frame'|'branded'|null, error: string|null, warning: string|null}
     */
    public function ensure(string $videoPath, array $details, bool $force = false): array
    {
        $existingPath = $this->sidecars->find($videoPath);

        if ($existingPath !== null && ! $force) {
            return $this->result($existingPath, 'existing');
        }

        $videoAbsolutePath = $this->mediaLibrary->path($videoPath);

        if ($videoAbsolutePath === null || ! is_file($videoAbsolutePath) || ! is_readable($videoAbsolutePath)) {
            $videoAbsolutePath = null;
        }

        $posterRelativePath = $this->sidecars->path($videoPath);
        $posterDirectory = dirname($posterRelativePath);

        if ($posterDirectory !== '.') {
            Storage::disk('local')->makeDirectory($posterDirectory);
        }

        $posterAbsolutePath = Storage::disk('local')->path($posterRelativePath);
        $errors = [];
        $fallbackWarning = null;

        if ($videoAbsolutePath === null) {
            if ($existingPath !== null && ! $force) {
                return $this->result($existingPath, 'existing');
            }

            $errors[] = 'The private video file is missing or unreadable.';
            $fallbackWarning = 'The private video file is missing or unreadable; a branded fallback poster was generated.';
            $embeddedCover = null;
        } else {
            try {
                $embeddedCover = $this->embeddedCoverExtractor->extract($videoAbsolutePath);
            } catch (RuntimeException $exception) {
                $embeddedCover = null;
                $errors[] = $exception->getMessage();
            }
        }

        if ($embeddedCover !== null) {
            try {
                $webpCover = $details['type'] === 'movie'
                    ? $this->artworkGenerator->convertToPortraitWebp($embeddedCover['contents'], 1280, 720)
                    : $this->artworkGenerator->convertToWebp($embeddedCover['contents']);
            } catch (RuntimeException $exception) {
                $webpCover = null;
                $errors[] = $exception->getMessage();
            }

            if ($webpCover !== null) {
                if (! $force) {
                    $existingPath = $this->sidecars->find($videoPath);

                    if ($existingPath !== null) {
                        return $this->result($existingPath, 'existing');
                    }
                }

                if (Storage::disk('local')->put($posterRelativePath, $webpCover['contents'])) {
                    return $this->result($posterRelativePath, 'embedded');
                }

                $errors[] = 'Unable to save the extracted cover to private storage.';
            }
        }

        if ($videoAbsolutePath !== null) {
            $configuredFfmpegBinary = config('services.ffmpeg_binary');
            $hasConfiguredFfmpegBinary = \is_string($configuredFfmpegBinary) && trim($configuredFfmpegBinary) !== '';
            $ffmpegBinary = $hasConfiguredFfmpegBinary
                ? (is_file($configuredFfmpegBinary) && is_executable($configuredFfmpegBinary)
                    ? $configuredFfmpegBinary
                    : null)
                : $this->executableFinder->find('ffmpeg');
            $ffmpegUnavailableError = $hasConfiguredFfmpegBinary
                ? 'The configured FFmpeg binary is missing or not executable.'
                : 'FFmpeg is unavailable for frame-based poster generation.';

            if ($ffmpegBinary === null) {
                $errors[] = $ffmpegUnavailableError;

                if ($existingPath !== null && ! $force) {
                    return $this->result($existingPath, 'existing');
                }

                $fallbackWarning = $ffmpegUnavailableError.' A branded fallback poster was generated.';
            } else {
                $frameError = $this->frameGenerator->generate(
                    $ffmpegBinary,
                    $videoAbsolutePath,
                    $posterAbsolutePath,
                    $force,
                    false,
                );

                if ($frameError === null && $this->sidecars->find($videoPath) !== null) {
                    return $this->result($posterRelativePath, 'frame');
                }

                $frameError ??= 'FFmpeg did not leave a valid private poster.';
                $errors[] = $frameError;

                if ($existingPath !== null && ! $force) {
                    return $this->result($existingPath, 'existing');
                }

                $fallbackWarning = $frameError.' A branded fallback poster was generated.';
            }
        }

        $brandedError = $this->artworkGenerator->generateBranded($posterAbsolutePath, $details);

        if ($brandedError === null && $this->sidecars->find($videoPath) !== null) {
            return $this->result($posterRelativePath, 'branded', $fallbackWarning);
        }

        $errors[] = $brandedError ?? 'Branded poster generation did not leave a valid private poster.';

        return $this->failed(implode(' ', array_filter($errors)));
    }

    /**
     * @param  'existing'|'embedded'|'frame'|'branded'  $source
     * @return array{path: string, source: 'existing'|'embedded'|'frame'|'branded', error: null, warning: string|null}
     */
    private function result(string $path, string $source, ?string $warning = null): array
    {
        return [
            'path' => $path,
            'source' => $source,
            'error' => null,
            'warning' => $warning,
        ];
    }

    /**
     * @return array{path: null, source: null, error: string, warning: null}
     */
    private function failed(string $error): array
    {
        return [
            'path' => null,
            'source' => null,
            'error' => $error,
            'warning' => null,
        ];
    }
}
