@extends('layouts.app')

@section('title', 'Your library')

@section('content')
    <div class="page-shell">
        <section class="hero hero-home" style="--hero-artwork: url('{{ asset('images/hero/central-perk-cafe.webp') }}')">
            <div class="hero-copy">
                <img class="hero-brand" src="{{ asset('images/branding/friends-tv-logo.webp') }}" alt="Friends TV" width="1200" height="400">
                <h1 class="sr-only">Friends TV: The Complete Series</h1>
                <div class="hero-series-title">The Complete Series</div>
                <div class="hero-badges">
                    <span>10 Seasons</span>
                    <span>1994 — 2004</span>
                    <span>Comedy</span>
                </div>
                <p>Follow the lives, love, and laughter of six friends in New York City.</p>
                @if ($continueWatching !== null)
                    <a class="button button-primary" href="{{ $continueWatching['type'] === 'movie' ? route('movies.show', $continueWatching['media']) : route('episodes.show', $continueWatching['media']) }}">
                        <span aria-hidden="true">▶</span> Continue watching
                    </a>
                @else
                    <a class="button button-primary" href="#seasons"><span aria-hidden="true">▶</span> Explore all seasons</a>
                @endif
            </div>
            <span class="hero-caption">NEW YORK CITY · YOUR PRIVATE COLLECTION</span>
        </section>

        <section class="content-section" id="continue">
            <div class="section-heading">
                <div>
                    <div class="eyebrow">RIGHT WHERE YOU LEFT OFF</div>
                    <h2>Continue watching</h2>
                </div>
                <a class="section-link" href="#seasons">Browse Friends seasons <span aria-hidden="true">→</span></a>
            </div>
            @if ($continueWatching !== null)
                @php
                    $progress = $continueWatching['progress'];
                    $media = $continueWatching['media'];
                    $isMovie = $continueWatching['type'] === 'movie';
                    $duration = (float) ($progress->duration_seconds ?? 0);
                    $percent = $duration > 0 ? min(100, (int) round($progress->position_seconds / $duration * 100)) : 0;
                    $continueUrl = $isMovie ? route('movies.show', $media) : route('episodes.show', $media);
                    $posterUrl = $isMovie
                        ? ($media->poster_path ? route('movies.poster', $media) : asset('images/thumbnails/coffee.webp'))
                        : route('episodes.poster', $media);
                @endphp
                <div class="episode-grid continue-grid">
                    <a class="episode-card continue-card" href="{{ $continueUrl }}">
                        <span class="episode-art">
                            <img src="{{ $posterUrl }}" alt="" loading="lazy">
                            <span class="episode-art-number">
                                @if ($isMovie)
                                    MOVIE
                                @else
                                    S{{ str_pad((string) $media->season_number, 2, '0', STR_PAD_LEFT) }} · E{{ str_pad((string) $media->episode_number, 2, '0', STR_PAD_LEFT) }}
                                @endif
                            </span>
                            <span class="episode-play continue-play" aria-hidden="true">
                                <svg viewBox="0 0 24 24"><path d="M9 5.5v13l10-6.5z"/></svg>
                                <span>Resume</span>
                            </span>
                        </span>
                        <span class="episode-card-meta">
                            <span class="episode-title">{{ $media->title }}</span>
                            <span class="episode-subtitle">
                                @if ($isMovie)
                                    Movie
                                @else
                                    Season {{ $media->season_number }} · Episode {{ $media->episode_number }}
                                @endif
                            </span>
                            <span class="progress-track"><span style="width: {{ $percent }}%"></span></span>
                        </span>
                    </a>
                </div>
            @else
                <div class="continue-empty">
                    <img src="{{ asset('images/thumbnails/coffee.webp') }}" alt="" loading="lazy">
                    <div>
                        <strong>Your next favorite is waiting.</strong>
                        <span>Start a movie or episode and your place will be saved here.</span>
                    </div>
                    <a class="button button-secondary" href="#seasons">Browse the library <span aria-hidden="true">→</span></a>
                </div>
            @endif
        </section>

        <section class="content-section" id="seasons">
            <div class="section-heading">
                <div>
                    <div class="eyebrow">FRIENDS · TEN SEASONS. COUNTLESS COMFORT EPISODES.</div>
                    <h2>Choose a season</h2>
                </div>
            </div>
            @include('catalog.partials.season-grid')
        </section>

        <section class="moments-strip" aria-label="Places and things from the show">
            <div><span class="eyebrow">A FEW FAMILIAR THINGS</span><strong>Every little detail feels like home.</strong></div>
            <img src="{{ asset('images/thumbnails/coffee.webp') }}" alt="A cup of coffee at Central Perk" loading="lazy">
            <img src="{{ asset('images/thumbnails/guitar.webp') }}" alt="A guitar by the orange couch" loading="lazy">
            <img src="{{ asset('images/thumbnails/duck.webp') }}" alt="A white duck in the apartment" loading="lazy">
            <img src="{{ asset('images/thumbnails/purple-frame.webp') }}" alt="The yellow frame on the purple apartment door" loading="lazy">
        </section>

        <footer class="site-footer"><span>Made for the people who know every line.</span><span>YOUR PRIVATE REWATCH CLUB</span></footer>
    </div>
@endsection
