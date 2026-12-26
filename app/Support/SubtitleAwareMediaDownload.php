<?php

namespace App\Support;

use App\Models\Episode;
use App\Models\Movie;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class SubtitleAwareMediaDownload
{
    public function __construct(
        private ExecutableFinder $executableFinder,
        private PrivateMediaLibrary $mediaLibrary,
        private MediaSubtitleInspector $subtitleInspector,
    ) {}

    public function download(
        Movie|Episode $media,
        string $selection,
        string $filename,
    ): BinaryFileResponse|StreamedResponse {
        abort_unless($media->is_available, 404);

        $sourcePath = $this->mediaLibrary->path($media->disk_path);
        abort_unless($sourcePath !== null && is_file($sourcePath) && is_readable($sourcePath), 404);

        if (function_exists('set_time_limit')) {
            set_time_limit(180);
        }

        if (preg_match('/\Atrack-([1-9][0-9]*)\z/', $selection, $matches) === 1) {
            $media->subtitleTracks()
                ->where('validation_status', 'validated')
                ->findOrFail((int) $matches[1]);
        }

        $inspection = $this->subtitleInspector->inspect($media);
        if ($inspection['status'] !== 'available' || $inspection['format'] === null) {
            throw new SubtitleDownloadException(
                'This video could not be checked for subtitle tracks. No download was generated.',
            );
        }
        $sourceInfo = [
            'format' => $inspection['format'],
            'streams' => array_map(
                static fn (array $stream): array => [
                    'index' => $stream['index'],
                    'codec_type' => 'subtitle',
                    'codec_name' => $stream['codec'],
                    'tags' => [
                        'language' => SubtitleLanguage::iso639Tag($stream['language']),
                        'title' => $stream['title'],
                    ],
                ],
                $inspection['streams'],
            ),
        ];
        $subtitle = $this->selectedSubtitle($media, $selection, $inspection);
        $hasEmbeddedSubtitles = collect($sourceInfo['streams'])
            ->contains(fn (array $stream): bool => ($stream['codec_type'] ?? null) === 'subtitle');

        if (($subtitle === null || $subtitle['type'] === 'burned_in') && ! $hasEmbeddedSubtitles) {
            return $this->mediaLibrary->download(
                $media->disk_path,
                $filename.'.mp4',
                'video/mp4',
            );
        }

        $this->ensureMp4Container($sourceInfo, $subtitle !== null);
        $ffmpeg = $this->binary('ffmpeg');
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

        if ($subtitle !== null && $subtitle['type'] === 'external') {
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

        if ($subtitle !== null && $subtitle['type'] === 'external') {
            $arguments = [
                ...$arguments,
                '-map',
                '1:0',
                '-c:s',
                'mov_text',
                '-metadata:s:s:0',
                'language='.$subtitle['language_tag'],
                '-metadata:s:s:0',
                'title='.$subtitle['name'],
            ];
        } elseif ($subtitle !== null && $subtitle['type'] === 'embedded') {
            $arguments = [
                ...$arguments,
                '-map',
                '0:'.$subtitle['index'],
                '-c:s',
                'mov_text',
                '-metadata:s:s:0',
                'language='.$subtitle['language_tag'],
                '-metadata:s:s:0',
                'title='.$subtitle['name'],
            ];
        } else {
            $arguments[] = '-sn';
        }

        $arguments = [
            ...$arguments,
            '-movflags',
            '+frag_keyframe+empty_moov+default_base_moof',
            '-f',
            'mp4',
            'pipe:1',
        ];

        $process = new Process($arguments);
        $process->setTimeout(120);
        $process->disableOutput();
        if (function_exists('set_time_limit')) {
            set_time_limit(180);
        }
        $initialOutput = '';
        $pendingOutput = '';
        $preflightComplete = false;
        $streaming = false;

        try {
            $process->start(function (string $type, string $buffer) use (
                &$initialOutput,
                &$pendingOutput,
                &$preflightComplete,
                &$streaming,
                $process,
            ): void {
                if ($type !== Process::OUT || ! $preflightComplete) {
                    return;
                }

                if ($streaming) {
                    $this->writeDownloadChunk($buffer);

                    if (connection_aborted() && $process->isRunning()) {
                        $process->stop(1);
                    }

                    return;
                }

                if ($initialOutput === '') {
                    $initialOutput = $buffer;

                    return;
                }

                $pendingOutput .= $buffer;
            });
            $producedOutput = $process->waitUntil(function (string $type, string $buffer) use (
                &$initialOutput,
                &$pendingOutput,
            ): bool {
                if ($type !== Process::OUT) {
                    return false;
                }

                if ($initialOutput === '') {
                    $initialOutput = $buffer;
                } else {
                    $pendingOutput .= $buffer;
                }

                return true;
            });
            $preflightComplete = true;
        } catch (ProcessStartFailedException|ProcessSignaledException|ProcessTimedOutException $exception) {
            if ($process->isRunning()) {
                $process->stop(1);
            }

            Log::warning('FFmpeg could not start a selected media download.', [
                'media_type' => $media instanceof Movie ? 'movie' : 'episode',
                'exception' => $exception::class,
            ]);

            throw $this->remuxFailure($subtitle !== null && $subtitle['type'] !== 'burned_in');
        }

        if (! $producedOutput
            || $initialOutput === ''
            || (! $process->isRunning() && ! $process->isSuccessful())) {
            Log::warning('FFmpeg returned an invalid selected media download.', [
                'media_type' => $media instanceof Movie ? 'movie' : 'episode',
                'exit_code' => $process->getExitCode(),
            ]);

            throw $this->remuxFailure($subtitle !== null && $subtitle['type'] !== 'burned_in');
        }

        $process->setTimeout(21600);
        $downloadFilename = $subtitle === null || $subtitle['type'] === 'burned_in'
            ? $filename.'.mp4'
            : $filename.'-'.$subtitle['language'].'.mp4';

        return response()->streamDownload(function () use (
            $process,
            &$initialOutput,
            &$pendingOutput,
            &$streaming,
        ): void {
            if (function_exists('set_time_limit')) {
                set_time_limit(0);
            }
            $this->writeDownloadChunk($initialOutput.$pendingOutput);
            $initialOutput = '';
            $pendingOutput = '';
            $streaming = true;

            try {
                $process->wait(function (string $type, string $buffer) use ($process): void {
                    if ($type !== Process::OUT) {
                        return;
                    }

                    $this->writeDownloadChunk($buffer);

                    if (connection_aborted() && $process->isRunning()) {
                        $process->stop(1);
                    }
                });
            } catch (ProcessSignaledException|ProcessStartFailedException|ProcessTimedOutException $exception) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }

                Log::warning('FFmpeg stopped while streaming a selected media download.', [
                    'exception' => $exception::class,
                ]);

                return;
            }

            if (! $process->isSuccessful()) {
                Log::warning('FFmpeg returned an incomplete selected media download.', [
                    'exit_code' => $process->getExitCode(),
                ]);
            }
        }, $downloadFilename, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Type' => 'video/mp4',
            'X-Accel-Buffering' => 'no',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param  array{
     *     status: 'available'|'unavailable',
     *     format: ?string,
     *     streams: list<array{index: int, language: ?string, codec: string, title: ?string, playable: bool}>,
     *     burned_in_language: ?string
     * }  $inspection
     * @return array{type: 'external', path: string, language: string, language_tag: string, name: string}
     *                                                                                                     |array{type: 'embedded', index: int, language: string, language_tag: string, name: string}
     *                                                                                                     |array{type: 'burned_in', language: string}
     *                                                                                                     |null
     */
    private function selectedSubtitle(Movie|Episode $media, string $selection, array $inspection): ?array
    {
        if ($selection === 'unknown') {
            $hasUnsupportedEmbeddedTracks = collect($inspection['streams'])->contains(
                fn (array $stream): bool => ! $stream['playable'],
            );
            throw new SubtitleDownloadException(
                $hasUnsupportedEmbeddedTracks
                    ? 'This embedded subtitle format cannot be selected safely. No download was generated.'
                    : 'Subtitle tracks could not be verified for this video. No download was generated.',
            );
        }

        if ($selection === 'off') {
            if ($inspection['burned_in_language'] !== null) {
                throw new SubtitleDownloadException(
                    'Burned-in subtitles are part of the video image and cannot be removed.',
                );
            }

            return null;
        }

        if ($selection === 'burned-in') {
            $language = $inspection['burned_in_language'];
            abort_unless($language !== null, 404);

            return ['type' => 'burned_in', 'language' => $language];
        }

        if (preg_match('/\Aembedded-(\d+)\z/', $selection, $matches) === 1) {
            $stream = collect($inspection['streams'])->first(
                fn (array $stream): bool => $stream['index'] === (int) $matches[1]
                    && $stream['playable'],
            );
            abort_unless(is_array($stream), 404);
            $language = $stream['language'];
            abort_unless($language !== null, 404);

            return [
                'type' => 'embedded',
                'index' => $stream['index'],
                'language' => $language,
                'language_tag' => SubtitleLanguage::iso639Tag($language) ?? 'und',
                'name' => $stream['title'] ?: SubtitleLanguage::LANGUAGE_NAMES[$language],
            ];
        }

        if ($selection === 'legacy') {
            $language = SubtitleLanguage::normalize($media->subtitle_language);
            abort_unless(
                $language !== null
                    && is_string($media->subtitle_path)
                    && $media->subtitle_path !== '',
                404,
            );

            $path = $media->subtitle_path;
            $name = SubtitleLanguage::LANGUAGE_NAMES[$language];
        } elseif (preg_match('/\Atrack-([1-9][0-9]*)\z/', $selection, $matches) === 1) {
            $track = $media->subtitleTracks()
                ->where('validation_status', 'validated')
                ->findOrFail((int) $matches[1]);
            $path = $track->disk_path;
            $language = SubtitleLanguage::normalize($track->language);
            abort_unless($language !== null, 404);
            $name = $track->language_name ?: SubtitleLanguage::LANGUAGE_NAMES[$language];
        } else {
            throw ValidationException::withMessages([
                'subtitle' => 'Select a validated subtitle option.',
            ]);
        }

        $languageTag = SubtitleLanguage::iso639Tag($language);
        abort_unless(
            $languageTag !== null
                && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['srt', 'vtt'], true),
            404,
        );

        $absolutePath = $this->mediaLibrary->path($path);
        abort_unless($absolutePath !== null && is_file($absolutePath) && is_readable($absolutePath), 404);

        return [
            'type' => 'external',
            'path' => $absolutePath,
            'language' => $language,
            'language_tag' => $languageTag,
            'name' => $name,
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

    private function writeDownloadChunk(string $chunk): void
    {
        if ($chunk === '') {
            return;
        }

        echo $chunk;

        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }

    private function remuxFailure(bool $embeddingSubtitle): SubtitleDownloadException
    {
        return new SubtitleDownloadException($embeddingSubtitle
            ? 'The selected subtitle could not be embedded while preserving the original audio and video. No alternate version was downloaded.'
            : 'Embedded subtitles could not be removed while preserving the original audio and video. No download was generated.');
    }
}
