<?php

namespace App\Http\Controllers;

use App\Models\Episode;
use App\Models\Movie;
use App\Support\MediaSubtitleInspector;
use App\Support\PrivateMediaLibrary;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class EmbeddedSubtitleController extends Controller
{
    public function showMovie(
        Movie $movie,
        int $streamIndex,
        MediaSubtitleInspector $subtitleInspector,
        PrivateMediaLibrary $mediaLibrary,
        ExecutableFinder $executableFinder,
    ): Response {
        abort_unless($movie->is_available, 404);

        return $this->playbackResponse($movie, $streamIndex, $subtitleInspector, $mediaLibrary, $executableFinder);
    }

    public function showEpisode(
        Episode $episode,
        int $streamIndex,
        MediaSubtitleInspector $subtitleInspector,
        PrivateMediaLibrary $mediaLibrary,
        ExecutableFinder $executableFinder,
    ): Response {
        $episode->loadMissing('series');
        abort_unless($episode->is_available && $episode->series?->is_available, 404);

        return $this->playbackResponse($episode, $streamIndex, $subtitleInspector, $mediaLibrary, $executableFinder);
    }

    private function playbackResponse(
        Movie|Episode $media,
        int $streamIndex,
        MediaSubtitleInspector $subtitleInspector,
        PrivateMediaLibrary $mediaLibrary,
        ExecutableFinder $executableFinder,
    ): Response {
        $inspection = $subtitleInspector->inspect($media);
        abort_unless($inspection['status'] === 'available', 404);

        $stream = collect($inspection['streams'])->first(
            fn (array $candidate): bool => $candidate['index'] === $streamIndex
                && $candidate['playable']
                && $candidate['language'] !== null,
        );
        abort_unless(is_array($stream), 404);

        $path = $mediaLibrary->path($media->disk_path);
        abort_unless($path !== null && is_file($path) && is_readable($path), 404);

        $cacheKey = 'embedded-subtitle-vtt:'.hash('sha256', implode('|', [
            $path,
            (string) filesize($path),
            (string) filemtime($path),
            (string) $streamIndex,
        ]));
        $contents = Cache::remember(
            $cacheKey,
            now()->addHours(6),
            fn (): string => $this->extract($media, $path, $streamIndex, $executableFinder),
        );

        return response($contents, 200, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'text/vtt; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function extract(
        Movie|Episode $media,
        string $path,
        int $streamIndex,
        ExecutableFinder $executableFinder,
    ): string {
        $configured = config('services.ffmpeg_binary');
        $binary = is_string($configured) && $configured !== ''
            ? $configured
            : $executableFinder->find('ffmpeg');
        abort_unless(is_string($binary) && is_file($binary) && is_executable($binary), 503, 'FFmpeg is unavailable for embedded subtitle playback.');

        $process = new Process([
            $binary,
            '-hide_banner',
            '-loglevel',
            'error',
            '-nostdin',
            '-i',
            $path,
            '-map',
            '0:'.$streamIndex,
            '-f',
            'webvtt',
            'pipe:1',
        ]);
        $process->setTimeout(120);

        try {
            $process->run();
        } catch (ProcessStartFailedException|ProcessSignaledException|ProcessTimedOutException $exception) {
            Log::warning('FFmpeg could not extract an embedded subtitle track.', [
                'media_type' => $media instanceof Movie ? 'movie' : 'episode',
                'media_id' => $media->getKey(),
                'stream_index' => $streamIndex,
                'exception' => $exception::class,
            ]);

            abort(500, 'The embedded subtitle could not be extracted.');
        }

        $contents = $process->getOutput();
        if (! $process->isSuccessful()
            || preg_match('/\A\s*WEBVTT\b/', $contents) !== 1
            || ! str_contains($contents, '-->')) {
            Log::warning('FFmpeg returned an invalid embedded subtitle track.', [
                'media_type' => $media instanceof Movie ? 'movie' : 'episode',
                'media_id' => $media->getKey(),
                'stream_index' => $streamIndex,
                'exit_code' => $process->getExitCode(),
            ]);

            abort(422, 'The embedded subtitle track contains no valid cues.');
        }

        return $contents;
    }
}
