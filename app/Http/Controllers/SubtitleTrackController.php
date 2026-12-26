<?php

namespace App\Http\Controllers;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\SubtitleTrack;
use App\Support\PrivateMediaLibrary;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

class SubtitleTrackController extends Controller
{
    public function showMovie(Movie $movie, SubtitleTrack $subtitleTrack, PrivateMediaLibrary $mediaLibrary): Response
    {
        abort_unless($movie->is_available, 404);
        $track = $movie->subtitleTracks()->whereKey($subtitleTrack->getKey())->firstOrFail();

        return $this->playbackResponse($track, $mediaLibrary);
    }

    public function showEpisode(Episode $episode, SubtitleTrack $subtitleTrack, PrivateMediaLibrary $mediaLibrary): Response
    {
        $episode->loadMissing('series');
        abort_unless($episode->is_available && $episode->series?->is_available, 404);
        $track = $episode->subtitleTracks()->whereKey($subtitleTrack->getKey())->firstOrFail();

        return $this->playbackResponse($track, $mediaLibrary);
    }

    private function playbackResponse(SubtitleTrack $track, PrivateMediaLibrary $mediaLibrary): Response
    {
        abort_unless($track->validation_status === 'validated', 404);
        $path = $mediaLibrary->path($track->disk_path);
        abort_unless(
            $path !== null
                && is_file($path)
                && is_readable($path)
                && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['srt', 'vtt'], true),
            404,
        );

        $contents = File::get($path);
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'srt') {
            $contents = preg_replace('/^(\d{2}:\d{2}:\d{2}),(\d{3}) --> (\d{2}:\d{2}:\d{2}),(\d{3})/m', '$1.$2 --> $3.$4', $contents) ?? $contents;
            $contents = "WEBVTT\n\n".ltrim($contents, "\xEF\xBB\xBF \t\n\r\0\x0B");
        }

        return response($contents, 200, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'text/vtt; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
