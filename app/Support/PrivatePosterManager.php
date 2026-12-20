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
        private ExecutableFinder $executableFinder,
    ) {}

    /**
     * @return array{path: string|null, source: 'existing'|'embedded'|'generated'|null, error: string|null}
     */
    public function ensure(string $videoPath): array
    {
        $disk = Storage::disk('local');
        $existingPath = $this->sidecars->find($videoPath);

        if ($existingPath !== null) {
            return ['path' => $existingPath, 'source' => 'existing', 'error' => null];
        }

        try {
            $embeddedCover = $this->embeddedCoverExtractor->extract($disk->path($videoPath));
        } catch (RuntimeException $exception) {
            return [
                'path' => null,
                'source' => null,
                'error' => $exception->getMessage(),
            ];
        }

        if ($embeddedCover !== null) {
            $posterPath = $this->sidecars->path($videoPath, $embeddedCover['extension']);

            if (! $disk->put($posterPath, $embeddedCover['contents'])) {
                return [
                    'path' => null,
                    'source' => null,
                    'error' => 'Unable to save the embedded cover to private storage.',
                ];
            }

            return ['path' => $posterPath, 'source' => 'embedded', 'error' => null];
        }

        $ffmpegBinary = $this->executableFinder->find('ffmpeg');

        if ($ffmpegBinary === null) {
            return [
                'path' => null,
                'source' => null,
                'error' => 'No supported embedded cover was found and FFmpeg is unavailable.',
            ];
        }

        $posterPath = $this->sidecars->path($videoPath, 'webp');
        $error = $this->frameGenerator->generate(
            $ffmpegBinary,
            $disk->path($videoPath),
            $disk->path($posterPath),
        );

        if ($error !== null) {
            return ['path' => null, 'source' => null, 'error' => $error];
        }

        return ['path' => $posterPath, 'source' => 'generated', 'error' => null];
    }
}
