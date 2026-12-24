@extends('layouts.app')

@section('title', 'Friends TV')

@section('content')
    <div class="page-shell">
        <section class="hero hero-home" style="--hero-artwork: url('{{ asset('images/hero/central-perk-cafe.webp') }}')">
            <div class="hero-copy">
                <img class="hero-brand" src="{{ asset('images/branding/friends-tv-logo.webp') }}?v=3" alt="Friends TV" width="1200" height="400">
                <h1 class="sr-only">Friends TV: The Complete Series</h1>
                <div class="hero-series-title">The Complete Series</div>
                <div class="hero-badges">
                    <span>10 Seasons</span>
                    <span>1994 — 2004</span>
                    <span>Comedy</span>
                </div>
                <p>Follow the lives, love, and laughter of six friends in New York City.</p>
                <div class="home-hero-actions {{ $continueWatchingUrl !== null ? 'has-continue' : '' }}">
                    <a class="button button-primary home-desktop-library-cta" href="{{ route('friends-library.index') }}">
                        <span class="hero-button-icon" aria-hidden="true">▶</span><span class="home-button-label">Pick something to watch</span>
                    </a>
                    @if ($continueWatchingUrl !== null)
                        <a class="button button-secondary home-desktop-continue-cta" href="{{ $continueWatchingUrl }}"><span class="home-button-label">Continue Watching</span></a>
                    @endif
                </div>
            </div>
            <span class="hero-caption">NEW YORK CITY · YOUR PRIVATE COLLECTION</span>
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

        <footer class="site-footer"><span>Made for the people who know every line.</span><span>FRIENDS TV · YOUR PRIVATE LIBRARY</span></footer>
    </div>
@endsection
