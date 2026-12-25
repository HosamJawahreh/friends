@extends('layouts.app')

@section('title', 'Season '.str_pad((string) $season, 2, '0', STR_PAD_LEFT))

@section('content')
    @php
        $seasonLabel = str_pad((string) $season, 2, '0', STR_PAD_LEFT);
        $seasonArtwork = 'images/seasons/season-'.$seasonLabel.'.jpg';
    @endphp

    <div class="page-shell season-page">
        <a class="back-link" href="{{ route('friends-library.index') }}#seasons"><span aria-hidden="true">←</span> All seasons</a>
        <section class="season-hero">
            <img class="season-hero-background" src="{{ asset('images/hero/central-perk-cafe.webp') }}" alt="">
            <div class="season-hero-vignette"></div>
            <div class="season-hero-copy">
                <div class="season-hero-details">
                    <div class="eyebrow"><span class="eyebrow-dot"></span> FRIENDS TV · THE COMPLETE SERIES</div>
                    <h1>Season <em>{{ $seasonLabel }}</em></h1>
                    <p>{{ $totalEpisodes }} {{ $totalEpisodes === 1 ? 'episode' : 'episodes' }} in your private collection</p>
                    <a class="button button-primary" href="#season-episodes">Browse episodes <span aria-hidden="true">↓</span></a>
                </div>
                <img class="season-hero-cover" src="{{ asset($seasonArtwork) }}" alt="Friends: The Complete Season {{ $seasonLabel }} DVD cover">
            </div>
        </section>

        <section class="content-section season-episodes" id="season-episodes">
            <div class="section-heading library-heading season-listing-heading">
                <div>
                    <div class="eyebrow">THE LAUGHS, THE LOVE, THE LITTLE MOMENTS</div>
                    <h2><span>Season</span> <em>{{ $seasonLabel }}</em> Episodes <span class="season-title-dots" aria-hidden="true"><i></i><i></i><i></i></span></h2>
                </div>
                <form class="search-form" method="GET" action="{{ route('seasons.show', $season) }}" role="search">
                    <label class="sr-only" for="season-search">Search Season {{ $season }} episodes</label>
                    <span aria-hidden="true">⌕</span>
                    <input id="season-search" name="q" value="{{ $search }}" placeholder="Find an episode..." autocomplete="off">
                    @if ($search !== '')
                        <a class="clear-search" href="{{ route('seasons.show', $season) }}" aria-label="Clear search">×</a>
                    @endif
                </form>
            </div>

            @if ($episodes->isNotEmpty())
                @include('catalog.partials.season-episode-grid', [
                    'episodes' => $episodes,
                    'seasonNumber' => $season,
                    'currentEpisodeId' => null,
                ])
            @else
                <div class="empty-state season-empty">
                    <div class="empty-icon" aria-hidden="true">✳</div>
                    @if ($search !== '')
                        <h3>No episodes match that search.</h3>
                        <p>Try a different title or filename.</p>
                    @else
                        <h3>This season is waiting for its episodes.</h3>
                        <p>Place MP4 files and any same-basename <b>.poster.webp</b> covers in <b>storage/app/private/friends/Season {{ $seasonLabel }}</b>, then run discovery to index them. Missing posters are generated automatically.</p>
                        <code>php artisan friends:discover-episodes</code>
                    @endif
                </div>
            @endif
        </section>

        <section class="content-section season-navigation" aria-labelledby="season-navigation-heading">
            <div class="section-heading">
                <div>
                    <div class="eyebrow">KEEP THE STORY GOING</div>
                    <h2 id="season-navigation-heading">Switch seasons</h2>
                </div>
            </div>
            @include('catalog.partials.season-grid', ['seasonCounts' => $seasonCounts, 'activeSeason' => $season])
        </section>
    </div>
@endsection
