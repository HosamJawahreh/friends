@extends('layouts.app')

@section('title', 'Friends TV')

@section('content')
    <div class="page-shell">
        <section class="hero hero-home" style="--hero-artwork: url('{{ asset('images/hero/central-perk-cafe.webp') }}')">
            <div class="hero-copy">
                <img class="hero-brand" src="{{ asset('images/branding/friends-tv-logo.webp') }}?v=3" alt="Friends TV" width="1200" height="400">
                <h1 class="sr-only">Friends TV: The Complete Series</h1>
                <div class="hero-series-title">{{ __('The Complete Series') }}</div>
                <div class="hero-badges">
                    <span>10 Seasons</span>
                    <span>1994 — 2004</span>
                    <span>Comedy</span>
                </div>
                <p>{{ __('Follow the lives, love, and laughter of six friends in New York City.') }}</p>
                <div class="home-hero-actions">
                    <a class="button button-primary home-desktop-library-cta" href="{{ route('home') }}">
                        <span class="hero-button-icon" aria-hidden="true">▶</span><span class="home-button-label">{{ __('Pick something to watch') }}</span>
                    </a>
                </div>
            </div>
            <span class="hero-caption">{{ __('NEW YORK CITY · YOUR PRIVATE COLLECTION') }}</span>
        </section>

        @if ($continueWatching !== null)
            <section class="friends-home-continue" aria-labelledby="friends-continue-heading">
                <a class="friends-home-continue-art" href="{{ $continueWatching['url'] }}" aria-label="{{ __('Continue') }} {{ $continueWatching['title'] }}">
                    <img src="{{ $continueWatching['poster_url'] }}" alt="" loading="lazy">
                    @if ($continueWatching['percent'] > 0)
                        <span class="friends-home-continue-progress"><span style="width: {{ $continueWatching['percent'] }}%"></span></span>
                    @endif
                </a>
                <div class="friends-home-continue-copy">
                    <div class="eyebrow" id="friends-continue-heading">{{ __('Continue Watching') }}</div>
                    <strong>{{ $continueWatching['title'] }}</strong>
                    <span>{{ $continueWatching['subtitle'] }}</span>
                </div>
                <a class="friends-home-continue-action" href="{{ $continueWatching['url'] }}">{{ __('Continue') }} <span aria-hidden="true">→</span></a>
            </section>
        @endif

        @if ($recentMedia->isNotEmpty())
            <section class="content-section friends-recent-section" aria-labelledby="friends-recent-heading">
                <div class="section-heading">
                    <div>
                        <div class="eyebrow">NEW TO YOUR LIBRARY</div>
                        <h2 id="friends-recent-heading">Recently added</h2>
                    </div>
                </div>
                <div class="friends-recent-grid">
                    @foreach ($recentMedia as $media)
                        <a class="friends-recent-card" href="{{ $media['url'] }}" aria-label="Open {{ $media['title'] }}">
                            <span class="friends-recent-art"><img src="{{ $media['poster_url'] }}" alt="" loading="lazy"></span>
                            <strong>{{ $media['title'] }}</strong>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif

        <section class="content-section" id="seasons">
            <div class="section-heading">
                <div>
                    <div class="eyebrow">{{ __('FRIENDS · TEN SEASONS. COUNTLESS COMFORT EPISODES.') }}</div>
                    <h2>{{ __('Choose a season') }}</h2>
                </div>
            </div>
            @include('catalog.partials.season-grid')
        </section>

    </div>
@endsection
