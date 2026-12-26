<?php

namespace App\Support;

use App\Models\Episode;
use App\Models\Movie;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Exception\ProcessException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class SubtitleAwareMediaDownload
{
    private const LANGUAGE_TAGS = [
        'ar' => 'ara',
        'en' => 'eng',
        'fr' => 'fra',
        'de' => 'deu',
        'es' => 'spa',
        'it' => 'ita',
        'pt' => 'por',
        'ru' => 'rus',
        'tr' => 'tur',
        'hi' => 'hin',
        'ja' => 'jpn',
        'ko' => 'kor',
        'zh' => 'zho',
        'nl' => 'nld',
        'sv' => 'swe',
        'pl' => 'pol',
        'he' => 'heb',
        'el' => 'ell',
        'id' => 'ind',
        'th' => 'tha',
        'uk' => 'ukr',
        'fa' => 'fas',
        'ro' => 'ron',
        'cs' => 'ces',
        'hu' => 'hun',
        'da' => 'dan',
        'fi' => 'fin',
        'no' => 'nor',
        'sr' => 'srp',
        'hr' => 'hrv',
        'bn' => 'ben',
        'ur' => 'urd',
        'vi' => 'vie',
        'ms' => 'msa',
    ];

    public function __construct(
        private ExecutableFinder $executableFinder,
        private PrivateMediaLibrary $mediaLibrary,
    ) {}

    public function download(
        Movie|Episode $media,
        string $selection,
        string $filename,
    ): BinaryFileResponse|StreamedResponse {
        abort_unless($media->is_available, 404);

        $sourcePath = $this->mediaLibrary->path($media->disk_path);
        abort_unless($sourcePath !== null && is_file($sourcePath) && is_readable($sourcePath), 404);

        $subtitle = $this->selectedSubtitle($media, $selection);
        $sourceInfo = $this->probe($sourcePath);
        $hasEmbeddedSubtitles = collect($sourceInfo['streams'])
            ->contains(fn (array $stream): bool => ($stream['codec_type'] ?? null) === 'subtitle');

        if ($subtitle === null && ! $hasEmbeddedSubtitles) {
            return $this->mediaLibrary->download(
                $media->disk_path,
                $filename.'.mp4',
                'video/mp4',
            );
        }

        $this->ensureMp4Container($sourceInfo, $subtitle !== null);
        $ffmpeg = $this->binary('ffmpeg');
        $temporaryPath = $this->temporaryMp4Path();
        $arguments = [
            $ffmpeg,
            '-hide_banner',
            '-loglevel',
            'error',
            '-nostdin',
            '-y',
            '-i',
            $sourcePath,
        ];

        if ($subtitle !== null) {
            $arguments = [...$arguments, '-i', $subtitle['path']];
        }

        $arguments = [
            ...$arguments,
            '-map',
            '0:v?',
            '-map',
            '0:a?',
            '-map_metadata',
            '0',
            '-map_chapters',
            '0',
            '-c:v',
            'copy',
            '-c:a',
            'copy',
        ];

        if ($subtitle !== null) {
            $arguments = [
                ...$arguments,
                '-map',
                '1:0',
                '-c:s',
                'mov_text',
                '-metadata:s:s:0',
                'language='.self::LANGUAGE_TAGS[$subtitle['language']],
                '-metadata:s:s:0',
                'title='.$subtitle['name'],
            ];
        } else {
            $arguments[] = '-sn';
        }

        $arguments = [
            ...$arguments,
            '-movflags',
            '+faststart',
            '-f',
            'mp4',
            $temporaryPath,
        ];

        $process = new Process($arguments);
        $process->setTimeout(21600);

        try {
            $process->run();
        } catch (ProcessException $exception) {
            $this->removeTemporaryFile($temporaryPath);
            Log::warning('FFmpeg could not prepare the selected media download.', [
                'media_type' => $media instanceof Movie ? 'movie' : 'episode',
                'exception' => $exception::class,
            ]);

            throw $this->remuxFailure($subtitle !== null);
        }

        if (! $process->isSuccessful() || ! is_file($temporaryPath) || filesize($temporaryPath) === 0) {
            $this->removeTemporaryFile($temporaryPath);
            Log::warning('FFmpeg returned an invalid selected media download.', [
                'media_type' => $media instanceof Movie ? 'movie' : 'episode',
                'exit_code' => $process->getExitCode(),
            ]);

            throw $this->remuxFailure($subtitle !== null);
        }

        $downloadFilename = $subtitle === null
            ? $filename.'.mp4'
            : $filename.'-'.$subtitle['language'].'.mp4';
        $response = response()->download($temporaryPath, $downloadFilename, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->deleteFileAfterSend(true);

        return $response;
    }

    /**
     * @return array{path: string, language: string, name: string}|null
     */
    private function selectedSubtitle(Movie|Episode $media, string $selection): ?array
    {
        if ($selection === 'off') {
            return null;
        }

        if ($selection === 'legacy') {
            abort_unless(
                in_array(strtolower((string) $media->subtitle_language), ['ar', 'ara'], true)
                    && is_string($media->subtitle_path)
                    && $media->subtitle_path !== '',
                404,
            );

            $path = $media->subtitle_path;
            $language = 'ar';
            $name = 'Arabic';
        } elseif (preg_match('/\Atrack-([1-9][0-9]*)\z/', $selection, $matches) === 1) {
            $track = $media->subtitleTracks()
                ->where('validation_status', 'validated')
                ->findOrFail((int) $matches[1]);
            $path = $track->disk_path;
            $language = strtolower($track->language);
            $name = $track->language_name ?: strtoupper($language);
        } else {
            throw ValidationException::withMessages([
                'subtitle' => 'Select a validated subtitle option.',
            ]);
        }

        abort_unless(
            isset(self::LANGUAGE_TAGS[$language])
                && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['srt', 'vtt'], true),
            404,
        );

        $absolutePath = $this->mediaLibrary->path($path);
        abort_unless($absolutePath !== null && is_file($absolutePath) && is_readable($absolutePath), 404);

        return [
            'path' => $absolutePath,
            'language' => $language,
            'name' => $name,
        ];
    }

    /**
     * @return array{format: string, streams: list<array<string, mixed>>}
     */
    private function probe(string $sourcePath): array
    {
        $process = new Process([
            $this->binary('ffprobe'),
            '-v',
            'error',
            '-show_entries',
            'format=format_name:stream=codec_type',
            '-of',
            'json',
            $sourcePath,
        ]);
        $process->setTimeout(120);

        try {
            $process->run();
        } catch (ProcessException $exception) {
            Log::warning('FFprobe could not inspect a selected media download.', [
                'exception' => $exception::class,
            ]);

            throw new SubtitleDownloadException(
                'This video could not be checked for subtitle tracks. No download was generated.',
            );
        }

        $data = json_decode($process->getOutput(), true);
        if (! $process->isSuccessful()
            || ! is_array($data)
            || ! is_string($data['format']['format_name'] ?? null)
            || ! is_array($data['streams'] ?? null)
            || ! collect($data['streams'])->contains(fn (array $stream): bool => ($stream['codec_type'] ?? null) === 'video')) {
            throw new SubtitleDownloadException(
                'This video could not be checked for subtitle tracks. No download was generated.',
            );
        }

        return [
            'format' => $data['format']['format_name'],
            'streams' => $data['streams'],
        ];
    }

    /**
     * @param  array{format: string, streams: list<array<string, mixed>>}  $sourceInfo
     */
    private function ensureMp4Container(array $sourceInfo, bool $embeddingSubtitle): void
    {
        $supportedFormats = ['mov', 'mp4', 'm4v', '3gp', '3g2', 'mj2'];
        $formats = explode(',', $sourceInfo['format']);

        if (array_intersect($formats, $supportedFormats) !== []) {
            return;
        }

        throw new SubtitleDownloadException($embeddingSubtitle
            ? 'The selected subtitle cannot be safely embedded in this video container. No alternate version was downloaded.'
            : 'Embedded subtitles cannot be removed safely from this video container. No download was generated.');
    }

    private function binary(string $name): string
    {
        $configured = config('services.'.$name.'_binary');
        $binary = is_string($configured) && $configured !== ''
            ? $configured
            : $this->executableFinder->find($name);

        if (! is_string($binary) || ! is_file($binary) || ! is_executable($binary)) {
            throw new SubtitleDownloadException(
                $name === 'ffmpeg'
                    ? 'FFmpeg is unavailable, so the selected subtitle could not be embedded. No alternate version was downloaded.'
                    : 'This video could not be checked for subtitle tracks. No download was generated.',
            );
        }

        return $binary;
    }

    private function temporaryMp4Path(): string
    {
        $stagingPath = tempnam(sys_get_temp_dir(), 'friends-media-download-');

        if ($stagingPath === false) {
            throw new SubtitleDownloadException('A temporary media download could not be created.');
        }

        $temporaryPath = $stagingPath.'.mp4';

        if (! rename($stagingPath, $temporaryPath)) {
            $this->removeTemporaryFile($stagingPath);

            throw new SubtitleDownloadException('A temporary media download could not be created.');
        }

        return $temporaryPath;
    }

    private function removeTemporaryFile(string $path): void
    {
        if (is_file($path) && ! unlink($path)) {
            Log::error('A temporary subtitle-aware media download could not be removed.', [
                'path' => $path,
            ]);
        }
    }

    private function remuxFailure(bool $embeddingSubtitle): SubtitleDownloadException
    {
        return new SubtitleDownloadException($embeddingSubtitle
            ? 'The selected subtitle could not be embedded while preserving the original audio and video. No alternate version was downloaded.'
            : 'Embedded subtitles could not be removed while preserving the original audio and video. No download was generated.');
    }
}
