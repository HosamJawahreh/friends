@extends('layouts.app')

@section('title', 'S'.str_pad((string) $episode->season_number, 2, '0', STR_PAD_LEFT).' · E'.str_pad((string) $episode->episode_number, 2, '0', STR_PAD_LEFT))

@section('content')
    @php
        $playerSeasonLabel = str_pad((string) $episode->season_number, 2, '0', STR_PAD_LEFT);
        $episodeThumbnails = ['coffee.webp', 'guitar.webp', 'pizza.webp', 'foosball.webp', 'duck.webp', 'purple-frame.webp'];
    @endphp

    <div class="player-page"
         data-progress-url="{{ route('episodes.progress', $episode) }}"
         data-resume="{{ $progress && ! $progress->completed_at ? $progress->position_seconds : 0 }}"
         data-next-url="{{ $nextEpisode ? route('episodes.show', ['episode' => $nextEpisode, 'autoplay' => 1]) : '' }}"
         data-autoplay="{{ request()->boolean('autoplay') ? '1' : '0' }}">
        <a class="back-link" href="{{ route('home') }}"><span aria-hidden="true">←</span> Back to all episodes</a>
        <div class="player-layout">
            <section class="watch-column">
                <div class="video-frame" id="video-frame" style="--player-poster: url('{{ asset('images/backgrounds/player-poster.webp') }}')">
                    <video id="episode-player" aria-label="{{ $episode->title }}" playsinline preload="metadata" poster="{{ asset('images/backgrounds/player-poster.webp') }}">
                        <source src="{{ route('episodes.stream', $episode) }}" type="video/mp4">
                        @if ($episode->subtitle_path)
                            <track kind="subtitles" src="{{ route('episodes.subtitle', $episode) }}" srclang="en" label="Subtitles">
                        @endif
                        Your browser does not support HTML video.
                    </video>
                    <div class="video-loading" id="video-loading" role="status">Getting your episode ready<span>…</span></div>
                    <div class="player-topline">
                        <span class="player-brand-mark">FRIENDS <i aria-hidden="true">•</i> TV</span>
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
                                <label class="sr-only" for="playback-speed">Playback speed</label>
                                <select id="playback-speed" class="player-speed" aria-label="Playback speed">
                                    <option value="0.75">0.75×</option>
                                    <option value="1" selected>1×</option>
                                    <option value="1.25">1.25×</option>
                                    <option value="1.5">1.5×</option>
                                    <option value="2">2×</option>
                                </select>
                                <button class="player-icon-button captions-toggle" id="captions-toggle" type="button"
                                        aria-label="{{ $episode->subtitle_path ? 'Turn subtitles on' : 'No subtitles available for this episode' }}"
                                        aria-pressed="false"
                                        title="{{ $episode->subtitle_path ? 'Subtitles off' : 'No subtitle file available' }}"
                                        @disabled(! $episode->subtitle_path)>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5.5h16v13H4zM7 10h4m2 0h4M7 14h3m3 0h4"/></svg>
                                </button>
                                <button class="player-icon-button" id="fullscreen-toggle" type="button" aria-label="Enter fullscreen">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 4H4v4m12-4h4v4M4 16v4h4m12-4v4h-4"/></svg>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="player-controls-row">
                    <span class="player-gesture-hint">Double-tap either side to skip 10 seconds <span aria-hidden="true">·</span> Space to play/pause <span aria-hidden="true">·</span> ← / → to seek</span>
                    @if ($nextEpisode)
                        <a class="next-episode-link" href="{{ route('episodes.show', $nextEpisode) }}">Next episode <span aria-hidden="true">→</span></a>
                    @endif
                    <span class="progress-status" id="progress-status" aria-live="polite"></span>
                </div>
                <div class="player-title-block">
                    <div class="eyebrow">THE ONE WHERE YOU PICKED UP AGAIN</div>
                    <h1>{{ $episode->title }}</h1>
                    <p>Season {{ $episode->season_number }} <span>·</span> Episode {{ $episode->episode_number }}</p>
                </div>
                <section class="player-season-episodes" aria-labelledby="player-season-heading">
                    <div class="player-season-heading">
                        <div>
                            <div class="eyebrow">YOUR PRIVATE LIBRARY</div>
                            <h2 id="player-season-heading">Season {{ $playerSeasonLabel }} episodes</h2>
                            <p>{{ $seasonEpisodes->count() }} {{ $seasonEpisodes->count() === 1 ? 'episode' : 'episodes' }} available</p>
                        </div>
                        <a class="player-season-view-all" href="{{ route('seasons.show', $episode->season_number) }}">View season <span aria-hidden="true">→</span></a>
                    </div>
                    <div class="player-season-list">
                        @foreach ($seasonEpisodes as $seasonEpisode)
                            @php
                                $seasonProgress = $seasonEpisode->watchProgress->first();
                                $progressDuration = (float) ($seasonProgress?->duration_seconds ?? 0);
                                $progressPercent = $progressDuration > 0
                                    ? min(100, (int) round($seasonProgress->position_seconds / $progressDuration * 100))
                                    : 0;
                                $isCurrentEpisode = $seasonEpisode->is($episode);
                                $episodeThumbnail = $episodeThumbnails[($seasonEpisode->episode_number - 1) % count($episodeThumbnails)];
                            @endphp
                            <a class="player-season-item {{ $isCurrentEpisode ? 'is-current' : '' }}"
                               href="{{ route('episodes.show', $seasonEpisode) }}"
                               @if ($isCurrentEpisode) aria-current="page" @endif>
                                <span class="player-season-item-art">
                                    <img src="{{ asset('images/thumbnails/'.$episodeThumbnail) }}" alt="" loading="lazy">
                                    <span aria-hidden="true">▶</span>
                                </span>
                                <span class="player-season-item-copy">
                                    <strong>{{ $seasonEpisode->episode_number }}. {{ $seasonEpisode->title }}</strong>
                                    <small>S{{ $playerSeasonLabel }} · E{{ str_pad((string) $seasonEpisode->episode_number, 2, '0', STR_PAD_LEFT) }}</small>
                                    @if ($progressPercent > 0 && $seasonProgress?->completed_at === null)
                                        <span class="progress-track"><span style="width: {{ $progressPercent }}%"></span></span>
                                    @endif
                                </span>
                                @if ($isCurrentEpisode)
                                    <span class="player-season-item-status">NOW PLAYING</span>
                                @else
                                    <span class="player-season-item-status" aria-hidden="true">▶</span>
                                @endif
                            </a>
                        @endforeach
                    </div>
                </section>
            </section>
            <aside class="up-next-panel">
                <div class="eyebrow">YOUR LITTLE WATCH PARTY</div>
                <h2>Settle in.</h2>
                <p>Your progress is saved just for you. Come back whenever.</p>
                <div class="up-next-divider"></div>
                @if ($nextEpisode)
                    <span class="up-next-label">UP NEXT</span>
                    <a class="up-next-card" href="{{ route('episodes.show', $nextEpisode) }}">
                        <span class="up-next-art">
                            <img src="{{ asset('images/thumbnails/'.['coffee.webp', 'guitar.webp', 'pizza.webp', 'foosball.webp', 'duck.webp', 'purple-frame.webp'][($nextEpisode->episode_number - 1) % 6]) }}" alt="" loading="lazy">
                            <span aria-hidden="true">▶</span>
                        </span>
                        <span>
                            <strong>{{ $nextEpisode->title }}</strong>
                            <small>S{{ str_pad((string) $nextEpisode->season_number, 2, '0', STR_PAD_LEFT) }} · E{{ str_pad((string) $nextEpisode->episode_number, 2, '0', STR_PAD_LEFT) }}</small>
                        </span>
                    </a>
                    <p class="autoplay-note">The next one starts automatically when this episode ends.</p>
                @else
                    <span class="up-next-label">YOUR LIBRARY</span>
                    <p class="autoplay-note">Add more episodes to your private library and they’ll show up here.</p>
                @endif
            </aside>
        </div>
    </div>
@endsection
