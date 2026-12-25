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
