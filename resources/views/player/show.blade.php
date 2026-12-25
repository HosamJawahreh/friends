@extends('layouts.app')

@section('title', 'S'.str_pad((string) $episode->season_number, 2, '0', STR_PAD_LEFT).' · E'.str_pad((string) $episode->episode_number, 2, '0', STR_PAD_LEFT))

@section('content')
    @php
        $playerSeasonLabel = str_pad((string) $episode->season_number, 2, '0', STR_PAD_LEFT);
        $playerSeasonUrl = $series->slug === 'friends'
            ? route('seasons.show', $episode->season_number)
            : route('series.seasons.show', ['series' => $series, 'season' => $episode->season_number]);
        $episodePosterUrl = $series->slug === 'friends'
            ? route('episodes.poster', $episode)
            : asset('images/backgrounds/non-friends-player-background.webp');
    @endphp

    <div class="player-page"
         data-progress-url="{{ route('episodes.progress', $episode) }}"
         data-resume="{{ $progress && ! $progress->completed_at ? $progress->position_seconds : 0 }}"
         data-next-url="{{ $nextEpisode ? route('episodes.show', ['episode' => $nextEpisode]) : '' }}"
         data-media-kind="episode">
        <a class="back-link" href="{{ $series->slug === 'friends' ? route('home') : route('series.show', $series) }}"><span aria-hidden="true">←</span> Back to {{ $series->slug === 'friends' ? 'Friends episodes' : $series->title }}</a>
        <div class="player-layout">
            <section class="watch-column">
                <div class="video-frame is-loading" id="video-frame" data-subtitle-style="{{ $isFilmohubSeries ? 'filmohub' : 'default' }}" style="--player-poster: url('{{ $episodePosterUrl }}')">
                    <video id="episode-player" aria-label="{{ $episode->title }}" playsinline preload="metadata" poster="{{ $episodePosterUrl }}">
                        <source src="{{ route('episodes.stream', $episode) }}" type="video/mp4">
                        @if ($episode->subtitle_path)
                            <track kind="subtitles" src="{{ route('episodes.subtitle', $episode) }}" srclang="{{ $episode->subtitle_language ?? 'en' }}" label="{{ $episode->subtitle_language === 'ar' ? 'Arabic' : 'Subtitles' }}" default>
                        @endif
                        Your browser does not support HTML video.
                    </video>
                    <div class="video-loading" id="video-loading" role="status" aria-label="Loading video">
                        <span class="video-loading-dots" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span>
                        <span class="video-loading-message" hidden></span>
                    </div>
                    <div class="player-topline">
                        <span class="player-brand-mark">{{ $series->slug === 'friends' ? 'FRIENDS' : $series->title }} <i aria-hidden="true">•</i> TV</span>
                        <span>S{{ str_pad((string) $episode->season_number, 2, '0', STR_PAD_LEFT) }} · E{{ str_pad((string) $episode->episode_number, 2, '0', STR_PAD_LEFT) }}</span>
                    </div>
                    <button class="player-center-play" id="center-play" type="button" aria-label="Play episode">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5.5v13l10-6.5z"/></svg>
                    </button>
                    <button class="player-tap-zone player-tap-back" id="tap-backward" type="button" aria-label="Double-tap to rewind 10 seconds">
                        <span class="player-tap-glyph" aria-hidden="true">↶<b>10</b></span>
                    </button>
                    <button class="player-tap-zone player-tap-forward" id="tap-forward" type="button" aria-label="Double-tap to skip forward 10 seconds">
                        <span class="player-tap-glyph" aria-hidden="true">↷<b>10</b></span>
                    </button>
                    <div class="skip-feedback" id="skip-feedback" role="status" aria-live="polite"></div>
                    <div class="player-controls-overlay" id="player-controls">
                        <div class="seek-control">
                            <label class="sr-only" for="video-seek">Seek through episode</label>
                            <input id="video-seek" class="video-seek" type="range" min="0" max="1000" value="0" step="1" aria-valuetext="00:00 of 00:00">
                        </div>
                        <div class="player-control-bar">
                            <div class="player-control-group player-control-main">
                                <button class="player-icon-button" id="play-toggle" type="button" aria-label="Play">
                                    <svg class="icon-play" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5.5v13l10-6.5z"/></svg>
                                    <svg class="icon-pause" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 5h4v14H7zm6 0h4v14h-4z"/></svg>
                                </button>
                                <button class="player-skip-button" id="skip-backward" type="button" aria-label="Rewind 10 seconds"><span aria-hidden="true">↶</span><b>10</b></button>
                                <button class="player-skip-button" id="skip-forward" type="button" aria-label="Forward 10 seconds"><span aria-hidden="true">↷</span><b>10</b></button>
                                <span class="player-time"><span id="current-time">00:00</span><i>/</i><span id="duration-time">00:00</span></span>
                            </div>
                            <div class="player-control-group player-control-tools">
                                <div class="player-volume-control">
                                    <button class="player-icon-button" id="mute-toggle" type="button" aria-label="Mute">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9v6h4l5 4V5L8 9H4zm12.5-.5a5 5 0 0 1 0 7m2-9a8 8 0 0 1 0 11"/></svg>
                                    </button>
                                    <label class="sr-only" for="volume-level">Volume</label>
                                    <input id="volume-level" class="volume-level" type="range" min="0" max="1" value="1" step="0.05">
                                </div>
                                <div class="player-brightness-control" id="brightness-control">
                                    <button class="player-icon-button player-brightness-toggle" id="brightness-toggle" type="button"
                                            aria-label="Adjust brightness" aria-expanded="false" aria-controls="brightness-popover"
                                            title="Brightness">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"></circle><path d="M12 2.5v2m0 15v2m9.5-9.5h-2m-15 0h-2m15.22-6.72-1.42 1.42M7.7 16.3l-1.42 1.42m11.44 0L16.3 16.3M7.7 7.7 6.28 6.28"></path></svg>
                                    </button>
                                    <div class="player-brightness-popover" id="brightness-popover" role="group" aria-label="Video brightness" hidden>
                                        <label class="player-brightness-label" for="brightness-level">
                                            <span>Brightness</span>
                                            <output id="brightness-value" for="brightness-level">100%</output>
                                        </label>
                                        <input id="brightness-level" class="brightness-level" type="range" min="50" max="150" value="100" step="1" aria-valuetext="100%">
                                        <div class="player-brightness-scale" aria-hidden="true"><span>Dim</span><span>Bright</span></div>
                                    </div>
                                </div>
                                <label class="sr-only" for="playback-speed">Playback speed</label>
                                <select id="playback-speed" class="player-speed" aria-label="Playback speed">
                                    <option value="0.75">0.75×</option>
                                    <option value="1" selected>1×</option>
                                    <option value="1.25">1.25×</option>
                                    <option value="1.5">1.5×</option>
                                    <option value="2">2×</option>
                                </select>
                                <button class="player-icon-button captions-toggle" id="captions-toggle" type="button"
                                        aria-label="{{ $episode->subtitle_path ? 'Turn subtitles off' : 'No subtitles available for this episode' }}"
                                        aria-pressed="{{ $episode->subtitle_path ? 'true' : 'false' }}"
                                        title="{{ $episode->subtitle_path ? 'Subtitles on' : 'No subtitle file available' }}"
                                        @disabled(! $episode->subtitle_path)>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5.5h16v13H4zM7 10h4m2 0h4M7 14h3m3 0h4"/></svg>
                                </button>
                                <button class="player-icon-button" id="fullscreen-toggle" type="button" aria-label="Enter fullscreen">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 4H4v4m12-4h4v4M4 16v4h4m12-4v4h-4"/></svg>
                                </button>
                                <button class="player-icon-button" id="pip-toggle" type="button" aria-label="Enter picture-in-picture">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><rect x="13" y="13" width="6" height="4" rx="1"/></svg>
                                </button>
                            </div>
                        </div>
                        @if ($nextEpisode)
                            <div class="up-next-overlay" id="up-next-overlay" hidden>
                                <article class="up-next-card" role="dialog" aria-labelledby="up-next-title">
                                    <div class="up-next-art">
                                        <img src="{{ route('episodes.poster', $nextEpisode) }}" alt="" loading="lazy">
                                        <span class="up-next-art-label">FRIENDS TV</span>
                                    </div>
                                    <div class="up-next-content">
                                        <div class="up-next-eyebrow">
                                            Up next
                                            <span>S{{ str_pad((string) $nextEpisode->season_number, 2, '0', STR_PAD_LEFT) }} · E{{ str_pad((string) $nextEpisode->episode_number, 2, '0', STR_PAD_LEFT) }}</span>
                                        </div>
                                        <h2 id="up-next-title">{{ $nextEpisode->title }}</h2>
                                        <p class="up-next-countdown" role="status">Starting automatically in <b>5</b> sec</p>
                                        <div class="up-next-actions">
                                            <a class="up-next-play" href="{{ route('episodes.show', ['episode' => $nextEpisode]) }}">
                                                Play next
                                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5.5v13l10-6.5z"/></svg>
                                            </a>
                                            <button class="up-next-cancel" type="button" data-up-next-cancel>Cancel</button>
                                        </div>
                                    </div>
                                </article>
                            </div>
                        @endif
                    </div>
                </div>
                <div class="player-controls-row">
                    <span class="player-gesture-hint">Double-tap either side to skip 10 seconds <span aria-hidden="true">·</span> Space to play/pause <span aria-hidden="true">·</span> ← / → to seek</span>
                    @if ($nextEpisode)
                        <a class="next-episode-link" href="{{ route('episodes.show', ['episode' => $nextEpisode]) }}">Next episode <span aria-hidden="true">→</span></a>
                    @endif
                    <span class="progress-status" id="progress-status" aria-live="polite"></span>
                </div>
                <div class="player-title-block">
                    <div class="eyebrow">THE ONE WHERE YOU PICKED UP AGAIN</div>
                    <h1>{{ $episode->title }}</h1>
                    <p>Season {{ $episode->season_number }} <span>·</span> Episode {{ $episode->episode_number }}</p>
                </div>
            </section>
        </div>
        <section class="player-season-episodes" aria-labelledby="player-season-heading">
            <div class="player-season-heading">
                <div>
                    <div class="eyebrow">YOUR PRIVATE LIBRARY</div>
                    <h2 id="player-season-heading">Season {{ $playerSeasonLabel }} episodes</h2>
                    <p>{{ $seasonEpisodes->count() }} {{ $seasonEpisodes->count() === 1 ? 'episode' : 'episodes' }} available</p>
                </div>
                <a class="player-season-view-all" href="{{ $playerSeasonUrl }}">View season <span aria-hidden="true">→</span></a>
            </div>
            @include('catalog.partials.season-episode-grid', [
                'episodes' => $seasonEpisodes,
                'seasonNumber' => $episode->season_number,
                'currentEpisodeId' => $episode->id,
            ])
        </section>
        <section class="content-section season-navigation" aria-labelledby="player-season-navigation-heading">
            <div class="section-heading">
                <div>
                    <div class="eyebrow">KEEP THE STORY GOING</div>
                    <h2 id="player-season-navigation-heading">Switch seasons</h2>
                </div>
            </div>
            @if ($series->slug === 'friends')
                @include('catalog.partials.season-grid', ['seasonCounts' => $seasonCounts, 'activeSeason' => $episode->season_number])
            @else
                @include('series.partials.season-grid', ['series' => $series, 'seasonCounts' => $seasonCounts, 'activeSeason' => $episode->season_number])
            @endif
        </section>
    </div>
@endsection
