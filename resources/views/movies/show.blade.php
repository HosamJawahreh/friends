@extends('layouts.app')

@section('title', $movie->title)

@section('content')
    <div class="page-shell movie-watch-page"
         data-movie-player-page
         data-progress-url="{{ route('movies.progress', $movie) }}"
         data-resume="{{ $progress && ! $progress->completed_at ? $progress->position_seconds : 0 }}">
        <a class="back-link" href="{{ route('movies.index', ['type' => 'movies']) }}"><span aria-hidden="true">←</span> All movies</a>

        <div class="player-layout movie-player-layout">
            <section class="watch-column">
                <div class="video-frame movie-video-frame" id="movie-video-frame" style="--player-poster: url('{{ route('movies.poster', $movie) }}')">
                    <video id="movie-player"
                           aria-label="{{ $movie->title }}"
                           playsinline
                           preload="metadata"
                           poster="{{ route('movies.poster', $movie) }}">
                        <source src="{{ route('movies.stream', $movie) }}" type="video/mp4">
                        Your browser does not support HTML video.
                    </video>
                    <div class="video-loading" id="movie-video-loading" role="status">Getting your movie ready<span>…</span></div>
                    <div class="player-topline">
                        <span class="player-brand-mark">FRIENDS <i aria-hidden="true">•</i> TV</span>
                        <span>MOVIE</span>
                    </div>
                    <button class="player-center-play" id="movie-center-play" type="button" aria-label="Play movie">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5.5v13l10-6.5z"/></svg>
                    </button>
                    <button class="player-tap-zone player-tap-back" id="movie-tap-backward" type="button" aria-label="Double-tap to rewind 10 seconds">
                        <span class="player-tap-glyph" aria-hidden="true">↶<b>10</b></span>
                    </button>
                    <button class="player-tap-zone player-tap-forward" id="movie-tap-forward" type="button" aria-label="Double-tap to skip forward 10 seconds">
                        <span class="player-tap-glyph" aria-hidden="true">↷<b>10</b></span>
                    </button>
                    <div class="skip-feedback" id="movie-skip-feedback" role="status" aria-live="polite"></div>
                    <div class="player-controls-overlay" id="movie-player-controls">
                        <div class="seek-control">
                            <label class="sr-only" for="movie-video-seek">Seek through movie</label>
                            <input id="movie-video-seek" class="video-seek" type="range" min="0" max="1000" value="0" step="1" aria-valuetext="00:00 of 00:00">
                        </div>
                        <div class="player-control-bar">
                            <div class="player-control-group player-control-main">
                                <button class="player-icon-button" id="movie-play-toggle" type="button" aria-label="Play">
                                    <svg class="icon-play" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5.5v13l10-6.5z"/></svg>
                                    <svg class="icon-pause" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 5h4v14H7zm6 0h4v14h-4z"/></svg>
                                </button>
                                <button class="player-skip-button" id="movie-skip-backward" type="button" aria-label="Rewind 10 seconds"><span aria-hidden="true">↶</span><b>10</b></button>
                                <button class="player-skip-button" id="movie-skip-forward" type="button" aria-label="Forward 10 seconds"><span aria-hidden="true">↷</span><b>10</b></button>
                                <span class="player-time"><span id="movie-current-time">00:00</span><i>/</i><span id="movie-duration-time">00:00</span></span>
                            </div>
                            <div class="player-control-group player-control-tools">
                                <div class="player-volume-control">
                                    <button class="player-icon-button" id="movie-mute-toggle" type="button" aria-label="Mute">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9v6h4l5 4V5L8 9H4zm12.5-.5a5 5 0 0 1 0 7m2-9a8 8 0 0 1 0 11"/></svg>
                                    </button>
                                    <label class="sr-only" for="movie-volume-level">Volume</label>
                                    <input id="movie-volume-level" class="volume-level" type="range" min="0" max="1" value="1" step="0.05">
                                </div>
                                <div class="player-brightness-control" id="movie-brightness-control">
                                    <button class="player-icon-button player-brightness-toggle" id="movie-brightness-toggle" type="button"
                                            aria-label="Adjust brightness" aria-expanded="false" aria-controls="movie-brightness-popover"
                                            title="Brightness">
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"></circle><path d="M12 2.5v2m0 15v2m9.5-9.5h-2m-15 0h-2m15.22-6.72-1.42 1.42M7.7 16.3l-1.42 1.42m11.44 0L16.3 16.3M7.7 7.7 6.28 6.28"></path></svg>
                                    </button>
                                    <div class="player-brightness-popover" id="movie-brightness-popover" role="group" aria-label="Video brightness" hidden>
                                        <label class="player-brightness-label" for="movie-brightness-level">
                                            <span>Brightness</span>
                                            <output id="movie-brightness-value" for="movie-brightness-level">100%</output>
                                        </label>
                                        <input id="movie-brightness-level" class="brightness-level" type="range" min="50" max="150" value="100" step="1" aria-valuetext="100%">
                                        <div class="player-brightness-scale" aria-hidden="true"><span>Dim</span><span>Bright</span></div>
                                    </div>
                                </div>
                                <label class="sr-only" for="movie-playback-speed">Playback speed</label>
                                <select id="movie-playback-speed" class="player-speed" aria-label="Playback speed">
                                    <option value="0.75">0.75×</option>
                                    <option value="1" selected>1×</option>
                                    <option value="1.25">1.25×</option>
                                    <option value="1.5">1.5×</option>
                                    <option value="2">2×</option>
                                </select>
                                <button class="player-icon-button" id="movie-fullscreen-toggle" type="button" aria-label="Enter fullscreen">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 4H4v4m12-4h4v4M4 16v4h4m12-4v4h-4"/></svg>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="player-controls-row">
                    <span class="player-gesture-hint">Double-tap either side to skip 10 seconds <span aria-hidden="true">·</span> Space to play/pause <span aria-hidden="true">·</span> ← / → to seek</span>
                    <span class="progress-status" id="movie-progress-status" role="status" aria-live="polite"></span>
                </div>
                <div class="movie-watch-heading">
                    <div class="eyebrow"><span class="eyebrow-dot"></span> YOUR PRIVATE MOVIE NIGHT</div>
                    <h1>{{ $movie->title }}</h1>
                    @if ($movie->description)
                        <p class="movie-watch-description">{{ $movie->description }}</p>
                    @endif
                </div>
            </section>
        </div>
    </div>
@endsection
