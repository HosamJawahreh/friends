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
     * @return array{path: string|null, source: 'existing'|'embedded'|'frame'|'branded'|null, error: string|null}
     */
    public function ensure(string $videoPath, array $details): array
    {
        $existingPath = $this->sidecars->find($videoPath);

        if ($existingPath !== null) {
            return $this->result($existingPath, 'existing');
        }

        $videoAbsolutePath = $this->mediaLibrary->path($videoPath);

        if ($videoAbsolutePath === null || ! is_file($videoAbsolutePath) || ! is_readable($videoAbsolutePath)) {
            return $this->failed('The private video file is missing or unreadable.');
        }

        $posterRelativePath = $this->sidecars->path($videoPath);
        $posterAbsolutePath = Storage::disk('local')->path($posterRelativePath);
        $errors = [];

        try {
            $embeddedCover = $this->embeddedCoverExtractor->extract($videoAbsolutePath);
        } catch (RuntimeException $exception) {
            $embeddedCover = null;
            $errors[] = $exception->getMessage();
        }

        if ($embeddedCover !== null) {
            try {
                $webpCover = $this->artworkGenerator->convertToWebp($embeddedCover['contents']);
            } catch (RuntimeException $exception) {
                $webpCover = null;
                $errors[] = $exception->getMessage();
            }

            if ($webpCover !== null) {
                $existingPath = $this->sidecars->find($videoPath);

                if ($existingPath !== null) {
                    return $this->result($existingPath, 'existing');
                }

                if (Storage::disk('local')->put($posterRelativePath, $webpCover['contents'])) {
                    return $this->result($posterRelativePath, 'embedded');
                }

                $errors[] = 'Unable to save the extracted cover to private storage.';
            }
        }

        $ffmpegBinary = $this->executableFinder->find('ffmpeg');

        if ($ffmpegBinary === null) {
            $errors[] = 'FFmpeg is unavailable for frame-based poster generation.';
        } else {
            $frameError = $this->frameGenerator->generate($ffmpegBinary, $videoAbsolutePath, $posterAbsolutePath);

            if ($frameError === null && $this->sidecars->find($videoPath) !== null) {
                return $this->result($posterRelativePath, 'frame');
            }

            $errors[] = $frameError ?? 'FFmpeg did not leave a valid private poster.';
        }

        $brandedError = $this->artworkGenerator->generateBranded($posterAbsolutePath, $details);

        if ($brandedError === null && $this->sidecars->find($videoPath) !== null) {
            return $this->result($posterRelativePath, 'branded');
        }

        $errors[] = $brandedError ?? 'Branded poster generation did not leave a valid private poster.';

        return $this->failed(implode(' ', array_filter($errors)));
    }

    /**
     * @param  'existing'|'embedded'|'frame'|'branded'  $source
     * @return array{path: string, source: 'existing'|'embedded'|'frame'|'branded', error: null}
     */
    private function result(string $path, string $source): array
    {
        return [
            'path' => $path,
            'source' => $source,
            'error' => null,
        ];
    }

    /**
     * @return array{path: null, source: null, error: string}
     */
    private function failed(string $error): array
    {
        return [
            'path' => null,
            'source' => null,
            'error' => $error,
        ];
    }
}
