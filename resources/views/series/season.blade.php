@extends('layouts.app')

@section('title', $series->title.' · Season '.str_pad((string) $season, 2, '0', STR_PAD_LEFT))

@section('content')
    @php
        $seasonLabel = str_pad((string) $season, 2, '0', STR_PAD_LEFT);
    @endphp

    <div class="page-shell series-season-page">
        <a class="back-link" href="{{ route('series.show', $series) }}"><span aria-hidden="true">←</span> {{ $series->title }}</a>

        <section class="series-season-hero">
            <div class="eyebrow"><span class="eyebrow-dot"></span> {{ mb_strtoupper($series->title) }}</div>
            <h1>Season <em>{{ $seasonLabel }}</em></h1>
            <p>{{ $totalEpisodes }} {{ $totalEpisodes === 1 ? 'episode' : 'episodes' }} in your private collection</p>
        </section>

        <section class="content-section season-episodes">
            <div class="section-heading library-heading season-listing-heading">
                <div>
                    <div class="eyebrow">YOUR PRIVATE SERIES LIBRARY</div>
                    <h2><span>{{ $series->title }} · Season</span> <em>{{ $seasonLabel }}</em> Episodes <span class="season-title-dots" aria-hidden="true"><i></i><i></i><i></i></span></h2>
                </div>
                <form class="search-form" method="GET" action="{{ route('series.seasons.show', ['series' => $series, 'season' => $season]) }}" role="search">
                    <label class="sr-only" for="series-season-search">Search Season {{ $season }} episodes</label>
                    <span aria-hidden="true">⌕</span>
                    <input id="series-season-search" name="q" value="{{ $search }}" placeholder="Find an episode..." autocomplete="off">
                    @if ($search !== '')
                        <a class="clear-search" href="{{ route('series.seasons.show', ['series' => $series, 'season' => $season]) }}" aria-label="Clear search">×</a>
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
                    <h3>No episodes match that search.</h3>
                    <p>Try a different title or filename.</p>
                </div>
            @endif
        </section>

        <section class="content-section season-navigation" aria-labelledby="series-season-navigation-heading">
            <div class="section-heading">
                <div>
                    <div class="eyebrow">KEEP THE STORY GOING</div>
                    <h2 id="series-season-navigation-heading">Switch seasons</h2>
                </div>
            </div>
            @include('series.partials.season-grid', ['series' => $series, 'seasonCounts' => $seasonCounts, 'activeSeason' => $season])
        </section>
    </div>
@endsection
