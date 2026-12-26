<?php

namespace App\Http\Controllers;

use App\Models\Episode;
use App\Models\SubtitleTrack;
use App\Support\PrivateMediaLibrary;
use App\Support\SubtitleAwareMediaDownload;
use App\Support\SubtitleChoiceResolver;
use App\Support\SubtitleDownloadException;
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
        SubtitleChoiceResolver $subtitleChoiceResolver,
    ): View {
        $episode->loadMissing('series');
        abort_unless($episode->is_available && $episode->series?->is_available, 404);
        $series = $episode->series;
        $isFilmohubSeries = $series->imports()
            ->where('source_url', 'like', 'https://www.filmohub.com/foreign/tv/%')
            ->exists();
        $seriesMetadata = $series->imports()
            ->latest('id')
            ->first(['source_metadata'])
            ?->source_metadata ?? [];
        $provider = strtolower(trim((string) (
            $seriesMetadata['selected_provider']
                ?? $seriesMetadata['provider']
                ?? ''
        )));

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
            ->unique(fn (SubtitleTrack $track): string => strtolower($track->language))
            ->values();
        $legacySubtitlePath = $episode->subtitle_path
            ? $mediaLibrary->path($episode->subtitle_path)
            : null;
        $legacySubtitleAvailable = $legacySubtitlePath !== null
            && is_file($legacySubtitlePath)
            && is_readable($legacySubtitlePath)
            && in_array(strtolower(pathinfo($legacySubtitlePath, PATHINFO_EXTENSION)), ['srt', 'vtt'], true);
        $legacyArabicSubtitleAvailable = $legacySubtitleAvailable
            && in_array(strtolower((string) $episode->subtitle_language), ['ar', 'ara'], true);
        if ($legacyArabicSubtitleAvailable) {
            $subtitleTracks = $subtitleTracks
                ->reject(fn (SubtitleTrack $track): bool => strtolower($track->language) === 'ar')
                ->values();
        }
        $legacySubtitleUrl = $legacyArabicSubtitleAvailable ? route('episodes.subtitle', $episode) : null;
        $requestedSubtitleChoice = $request->session()->get('selected_subtitle_choice');
        $selectedSubtitleChoice = $subtitleChoiceResolver->resolve(
            $request->user()->preferred_subtitle_language,
            $subtitleTracks,
            $legacyArabicSubtitleAvailable,
            ! $isFilmohubSeries && in_array($provider, ['qfilm', 'akwam'], true),
            is_string($requestedSubtitleChoice) ? $requestedSubtitleChoice : null,
        );
        $selectedTrack = preg_match('/\Atrack-([1-9][0-9]*)\z/', $selectedSubtitleChoice, $matches) === 1
            ? $subtitleTracks->first(
                fn (SubtitleTrack $track): bool => (int) $track->getKey() === (int) $matches[1],
            )
            : null;
        $subtitleUrl = match (true) {
            $selectedSubtitleChoice === 'legacy' => $legacySubtitleUrl,
            $selectedTrack instanceof SubtitleTrack => route('episodes.subtitle-tracks.show', [$episode, $selectedTrack]),
            default => null,
        };
        $subtitleLanguages = $subtitleSearch->languageOptions();
        $subtitleLanguage = $selectedTrack instanceof SubtitleTrack
            ? strtolower($selectedTrack->language)
            : ($selectedSubtitleChoice === 'legacy' ? 'ar' : 'en');
        $subtitleLabel = $selectedTrack instanceof SubtitleTrack
            ? ($selectedTrack->label ?: ($selectedTrack->language_name ?: strtoupper($subtitleLanguage)))
            : ($subtitleLanguages[$subtitleLanguage] ?? 'Subtitles');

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
            'selectedSubtitleChoice' => $selectedSubtitleChoice,
            'subtitleUrl' => $subtitleUrl,
            'subtitleLanguage' => $subtitleLanguage,
            'subtitleLabel' => $subtitleLabel,
            'legacySubtitleUrl' => $legacySubtitleUrl,
            'subtitleLanguages' => $subtitleLanguages,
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

    public function download(
        Request $request,
        Episode $episode,
        SubtitleAwareMediaDownload $mediaDownload,
    ): BinaryFileResponse|RedirectResponse|StreamedResponse {
        $episode->loadMissing('series');
        abort_unless($episode->is_available && $episode->series?->is_available, 404);
        $selection = $request->validate([
            'subtitle' => ['sometimes', 'string', 'regex:/\A(?:off|legacy|track-[1-9][0-9]*)\z/'],
        ])['subtitle'] ?? 'off';
        $seriesTitle = Str::slug($episode->series->title);
        $seriesTitle = $seriesTitle === '' ? 'series-'.$episode->series_id : $seriesTitle;
        $episodeTitle = Str::slug($episode->title);
        $filename = sprintf(
            '%s-s%02de%02d%s',
            $seriesTitle,
            $episode->season_number,
            $episode->episode_number,
            $episodeTitle === '' ? '' : '-'.$episodeTitle,
        );

        try {
            return $mediaDownload->download($episode, $selection, $filename);
        } catch (SubtitleDownloadException $exception) {
            return redirect()
                ->route('episodes.show', $episode)
                ->with('subtitle_download_error', $exception->getMessage())
                ->with('selected_subtitle_choice', $selection);
        }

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
