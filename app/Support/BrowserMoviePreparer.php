<?php

namespace App\Support;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class BrowserMoviePreparer
{
    public function __construct(private ExecutableFinder $executableFinder) {}

    /**
     * @return array{prepared: bool, video_codec: string, audio_codec: string|null, message: string}
     */
    public function prepare(string $videoPath): array
    {
        $absolutePath = realpath($videoPath);

        if ($absolutePath === false || ! is_file($absolutePath) || ! is_readable($absolutePath)) {
            throw new RuntimeException('The private movie file is missing or unreadable.');
        }

        $ffmpeg = $this->binary('ffmpeg');
        $ffprobe = $this->binary('ffprobe');
        $streams = $this->probe($ffprobe, $absolutePath);
        $video = collect($streams)->firstWhere('codec_type', 'video');
        $audio = collect($streams)->firstWhere('codec_type', 'audio');
        $videoCodec = strtolower((string) ($video['codec_name'] ?? ''));
        $audioCodec = $audio === null ? null : strtolower((string) ($audio['codec_name'] ?? ''));
        $needsVideoConversion = $videoCodec !== '' && $videoCodec !== 'h264';
        $needsAudioConversion = $audio !== null
            && ! in_array($audioCodec, ['aac', 'mp3'], true);

        if (! $needsVideoConversion && ! $needsAudioConversion) {
            return [
                'prepared' => false,
                'video_codec' => $videoCodec !== '' ? $videoCodec : 'unknown',
                'audio_codec' => $audioCodec,
                'message' => 'This movie is already browser-compatible.',
            ];
        }

        $temporaryPath = tempnam(dirname($absolutePath), '.friends-browser-');

        if ($temporaryPath === false) {
            throw new RuntimeException('Unable to create a temporary browser-compatible MP4.');
        }

        $temporaryMp4 = $temporaryPath.'.mp4';
        if (! rename($temporaryPath, $temporaryMp4)) {
            throw new RuntimeException('Unable to create the browser-compatible MP4 staging file.');
        }

        $arguments = [
            $ffmpeg,
            '-hide_banner',
            '-loglevel',
            'error',
            '-nostdin',
            '-y',
            '-i',
            $absolutePath,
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

        $arguments = [...$arguments, '-movflags', '+faststart', $temporaryMp4];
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

        if (! rename($temporaryMp4, $absolutePath)) {
            if (is_file($temporaryMp4)) {
                unlink($temporaryMp4);
            }

            throw new RuntimeException('Unable to replace the private movie with the browser-compatible MP4.');
        }

        return [
            'prepared' => true,
            'video_codec' => $needsVideoConversion ? 'h264' : $videoCodec,
            'audio_codec' => $needsAudioConversion ? 'aac' : $audioCodec,
            'message' => 'The movie was converted and is ready for browser playback.',
        ];
    }

    private function binary(string $name): string
    {
        $configured = $name === 'ffmpeg' ? config('services.ffmpeg_binary') : null;

        if (is_string($configured) && $configured !== '') {
            $binary = $configured;
        } else {
            $binary = $this->executableFinder->find($name);
        }

        if (! is_string($binary) || ! is_file($binary) || ! is_executable($binary)) {
            throw new RuntimeException(strtoupper($name).' is unavailable.');
        }

        return $binary;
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

        $data = json_decode($process->getOutput(), true);

        return is_array($data['streams'] ?? null) ? $data['streams'] : [];
    }
}
