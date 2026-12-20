@extends('layouts.app')

@section('title', 'Season '.str_pad((string) $season, 2, '0', STR_PAD_LEFT))

@section('content')
    @php
        $seasonLabel = str_pad((string) $season, 2, '0', STR_PAD_LEFT);
        $seasonArtwork = 'images/seasons/season-'.$seasonLabel.'.jpg';
    @endphp

    <div class="page-shell season-page">
        <a class="back-link" href="{{ route('home') }}#seasons"><span aria-hidden="true">←</span> All seasons</a>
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
            <div class="section-heading library-heading">
                <div>
                    <div class="eyebrow">THE LAUGHS, THE LOVE, THE LITTLE MOMENTS</div>
                    <h2>Season {{ $seasonLabel }} episodes</h2>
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
                <div class="season-episode-grid">
                    @foreach ($episodes as $episode)
                        @php
                            $progress = $episode->watchProgress->first();
                            $duration = (float) ($progress?->duration_seconds ?? 0);
                            $percent = $duration > 0 ? min(100, (int) round($progress->position_seconds / $duration * 100)) : 0;
                        @endphp
                        <a class="season-episode-card" href="{{ route('episodes.show', $episode) }}">
                            <span class="season-episode-art">
                                <img src="{{ route('episodes.poster', $episode) }}" alt="" loading="lazy">
                                <span class="season-episode-code" aria-hidden="true">S{{ $seasonLabel }}E{{ str_pad((string) $episode->episode_number, 2, '0', STR_PAD_LEFT) }}</span>
                                <span class="season-episode-play" aria-hidden="true">▶</span>
                            </span>
                            <span class="season-episode-copy">
                                <span class="season-episode-heading">
                                    <strong>{{ $episode->episode_number }}. {{ $episode->title }}</strong>
                                </span>
                                @if ($percent > 0 && $progress?->completed_at === null)
                                    <span class="progress-track"><span style="width: {{ $percent }}%"></span></span>
                                @endif
                            </span>
                        </a>
                    @endforeach
                </div>
            @else
                <div class="empty-state season-empty">
                    <div class="empty-icon" aria-hidden="true">✳</div>
                    @if ($search !== '')
                        <h3>No episodes match that search.</h3>
                        <p>Try a different title or filename.</p>
                    @else
                        <h3>This season is waiting for its episodes.</h3>
                        <p>Place your MP4 files in <b>storage/app/private/friends/Season {{ $seasonLabel }}</b>, then run discovery to index them. Embedded or sidecar covers are reused; FFmpeg is only needed for generated fallback covers.</p>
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
            @include('catalog.partials.season-grid')
        </section>
    </div>
@endsection
