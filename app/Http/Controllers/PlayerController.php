<?php

namespace App\Http\Controllers;

use App\Models\Episode;
use App\Models\SubtitleTrack;
use App\Support\PrivateMediaLibrary;
use App\Support\SubtitleSearchService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PlayerController extends Controller
{
    public function show(
        Request $request,
        Episode $episode,
        SubtitleSearchService $subtitleSearch,
        PrivateMediaLibrary $mediaLibrary,
    ): View {
        $episode->loadMissing('series');
        abort_unless($episode->is_available && $episode->series?->is_available, 404);
        $series = $episode->series;
        $isFilmohubSeries = $series->imports()
            ->where('source_url', 'like', 'https://www.filmohub.com/foreign/tv/%')
            ->exists();

        $progress = $request->user()->watchProgress()
            ->where('episode_id', $episode->id)
            ->first();

        $nextEpisode = $series->episodes()
            ->where('is_available', true)
            ->where(function ($query) use ($episode): void {
                $query->where('season_number', '>', $episode->season_number)
                    ->orWhere(function ($query) use ($episode): void {
                        $query->where('season_number', $episode->season_number)
                            ->where('episode_number', '>', $episode->episode_number);
                    });
            })
            ->orderBy('season_number')
            ->orderBy('episode_number')
            ->first();

        $seasonEpisodes = $series->episodes()
            ->where('is_available', true)
            ->where('season_number', $episode->season_number)
            ->select(['id', 'season_number', 'episode_number', 'title'])
            ->with(['watchProgress' => fn ($query) => $query->where('user_id', $request->user()->id)])
            ->orderBy('episode_number')
            ->get();

        $seasonCounts = $series->episodes()
            ->where('is_available', true)
            ->selectRaw('season_number, count(*) as episode_count')
            ->groupBy('season_number')
            ->pluck('episode_count', 'season_number');
        $subtitleTracks = $episode->subtitleTracks()
            ->where('validation_status', 'validated')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(function (SubtitleTrack $track) use ($mediaLibrary): bool {
                $path = $mediaLibrary->path($track->disk_path);

                return $path !== null
                    && is_file($path)
                    && is_readable($path)
                    && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['srt', 'vtt'], true);
            })
            ->values();
        $legacySubtitlePath = $episode->subtitle_path
            ? $mediaLibrary->path($episode->subtitle_path)
            : null;
        $legacySubtitleAvailable = $legacySubtitlePath !== null
            && is_file($legacySubtitlePath)
            && is_readable($legacySubtitlePath)
            && in_array(strtolower(pathinfo($legacySubtitlePath, PATHINFO_EXTENSION)), ['srt', 'vtt'], true);
        $legacySubtitleUrl = $legacySubtitleAvailable ? route('episodes.subtitle', $episode) : null;
        $legacySubtitleDownloadUrl = $legacySubtitleAvailable ? route('episodes.subtitle.download', $episode) : null;
        $selectedSubtitleTrack = $legacySubtitleAvailable ? null : $subtitleTracks->last();
        $subtitleUrl = $selectedSubtitleTrack !== null
            ? route('episodes.subtitle-tracks.show', [$episode, $selectedSubtitleTrack])
            : $legacySubtitleUrl;
        $subtitleLanguage = $selectedSubtitleTrack?->language
            ?? ($legacySubtitleAvailable ? strtolower($episode->subtitle_language ?: 'en') : 'en');

        return view('player.show', [
            'episode' => $episode,
            'series' => $series,
            'isFilmohubSeries' => $isFilmohubSeries,
            'progress' => $progress,
            'nextEpisode' => $nextEpisode,
            'seasonEpisodes' => $seasonEpisodes,
            'seasonCounts' => $seasonCounts,
            'isSeriesFavorited' => $request->user()->favoriteSeries()->whereKey($series->getKey())->exists(),
            'subtitleTracks' => $subtitleTracks,
            'selectedSubtitleTrack' => $selectedSubtitleTrack,
            'subtitleUrl' => $subtitleUrl,
            'subtitleLanguage' => $subtitleLanguage,
            'subtitleLabel' => $selectedSubtitleTrack?->label
                ?? ($legacySubtitleAvailable
                    ? ($subtitleSearch->languageOptions()[$subtitleLanguage] ?? strtoupper($subtitleLanguage))
                    : 'Subtitles'),
            'legacySubtitleUrl' => $legacySubtitleUrl,
            'legacySubtitleDownloadUrl' => $legacySubtitleDownloadUrl,
            'subtitleLanguages' => $subtitleSearch->languageOptions(),
        ]);
    }

    public function poster(Episode $episode, PrivateMediaLibrary $mediaLibrary): BinaryFileResponse|RedirectResponse
    {
        $episode->loadMissing('series');
        abort_unless($episode->is_available && $episode->series?->is_available, 404);

        if ($episode->series?->slug !== 'friends') {
            return redirect(asset('images/backgrounds/cinematic-movie-placeholder.webp'));
        }

        $videoPath = pathinfo($episode->disk_path);
        $posterRelativePath = $videoPath['dirname'].'/'.$videoPath['filename'].'.poster.webp';
        $posterPath = $mediaLibrary->path($posterRelativePath);

        if ($posterPath === null || ! is_file($posterPath) || ! is_readable($posterPath)) {
            if ($episode->series?->slug !== 'friends') {
                return redirect(asset('images/backgrounds/cinematic-movie-placeholder.webp'));
            }

            $season = str_pad((string) $episode->season_number, 2, '0', STR_PAD_LEFT);

            return redirect(asset('images/seasons/season-'.$season.'.jpg'));
        }

        return response()->file($posterPath, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }

    public function stream(Request $request, Episode $episode, PrivateMediaLibrary $mediaLibrary): BinaryFileResponse|StreamedResponse
    {
        abort_unless($episode->is_available && $episode->series?->is_available, 404);

        $rangeHeader = $request->header('Range');

        if ($rangeHeader === null) {
            return $mediaLibrary->binaryStream($episode->disk_path);
        }

        return $mediaLibrary->stream($episode->disk_path, $rangeHeader);
    }

    public function download(Episode $episode, PrivateMediaLibrary $mediaLibrary): StreamedResponse
    {
        $episode->loadMissing('series');
        abort_unless($episode->is_available && $episode->series?->is_available, 404);
        $filename = Str::slug($episode->title);
        $filename = ($filename === '' ? 'episode-'.$episode->getKey() : $filename).'.mp4';

        return $mediaLibrary->download($episode->disk_path, $filename, 'video/mp4');
    }

    public function downloadSubtitle(Episode $episode, PrivateMediaLibrary $mediaLibrary): StreamedResponse
    {
        $episode->loadMissing('series');
        abort_unless($episode->is_available && $episode->series?->is_available && $episode->subtitle_path, 404);
        $extension = strtolower(pathinfo($episode->subtitle_path, PATHINFO_EXTENSION));
        abort_unless(in_array($extension, ['srt', 'vtt'], true), 404);
        $filename = Str::slug($episode->title);
        $filename = ($filename === '' ? 'episode-'.$episode->getKey() : $filename).'.'.$extension;

        return $mediaLibrary->download($episode->subtitle_path, $filename, 'text/plain; charset=UTF-8');
    }

    public function subtitle(Episode $episode, PrivateMediaLibrary $mediaLibrary)
    {
        abort_unless($episode->is_available && $episode->series?->is_available && $episode->subtitle_path, 404);
        $path = $mediaLibrary->path($episode->subtitle_path);
        abort_unless($path !== null && is_file($path) && is_readable($path), 404);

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
