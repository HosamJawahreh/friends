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
                @if ($continueWatching->isNotEmpty())
                    <a class="button button-primary" href="{{ route('episodes.show', $continueWatching->first()->episode) }}">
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
                <a class="section-link" href="#episodes">Browse all episodes <span aria-hidden="true">→</span></a>
            </div>
            @if ($continueWatching->isNotEmpty())
                <div class="episode-grid continue-grid">
                    @foreach ($continueWatching as $progress)
                        @php
                            $episode = $progress->episode;
                            $duration = (float) ($progress->duration_seconds ?? 0);
                            $percent = $duration > 0 ? min(100, (int) round($progress->position_seconds / $duration * 100)) : 0;
                        @endphp
                        <a class="episode-card continue-card" href="{{ route('episodes.show', $episode) }}">
                            <span class="episode-art">
                                <img src="{{ route('episodes.poster', $episode) }}" alt="" loading="lazy">
                                <span class="episode-art-number">S{{ str_pad((string) $episode->season_number, 2, '0', STR_PAD_LEFT) }} · E{{ str_pad((string) $episode->episode_number, 2, '0', STR_PAD_LEFT) }}</span>
                                <span class="episode-play continue-play" aria-hidden="true">
                                    <svg viewBox="0 0 24 24"><path d="M9 5.5v13l10-6.5z"/></svg>
                                    <span>Resume</span>
                                </span>
                            </span>
                            <span class="episode-card-meta">
                                <span class="episode-title">{{ $episode->title }}</span>
                                <span class="episode-subtitle">Season {{ $episode->season_number }} · Episode {{ $episode->episode_number }}</span>
                                <span class="progress-track"><span style="width: {{ $percent }}%"></span></span>
                            </span>
                        </a>
                    @endforeach
                </div>
            @else
                <div class="continue-empty">
                    <img src="{{ asset('images/thumbnails/coffee.webp') }}" alt="" loading="lazy">
                    <div>
                        <strong>Your next favorite is waiting.</strong>
                        <span>Start an episode and your place will be saved here.</span>
                    </div>
                    <a class="button button-secondary" href="#seasons">Find an episode <span aria-hidden="true">→</span></a>
                </div>
            @endif
        </section>

        <section class="content-section" id="seasons">
            <div class="section-heading">
                <div>
                    <div class="eyebrow">TEN SEASONS. COUNTLESS COMFORT EPISODES.</div>
                    <h2>Choose a season</h2>
                </div>
            </div>
            <div class="season-grid">
                @for ($season = 1; $season <= 10; $season++)
                    <a class="season-card" href="{{ route('seasons.show', $season) }}" aria-label="Browse Season {{ $season }}, {{ $seasonCounts[$season] ?? 0 }} available episodes">
                        <span class="season-card-art">
                            <img src="{{ asset('images/seasons/season-'.str_pad((string) $season, 2, '0', STR_PAD_LEFT).'.jpg') }}" alt="" loading="lazy">
                            <span class="season-card-label" aria-hidden="true">
                                <span>SEASON</span>
                                <strong>{{ $season }}</strong>
                            </span>
                        </span>
                    </a>
                @endfor
            </div>
        </section>

        <section class="content-section episode-library" id="episodes">
            <div class="section-heading library-heading">
                <div>
                    <div class="eyebrow">FIND YOUR FAVORITE MOMENT</div>
                    <h2>Search the library</h2>
                </div>
                <form class="search-form" method="GET" action="{{ route('home') }}" role="search">
                    <label class="sr-only" for="episode-search">Search episodes</label>
                    <span aria-hidden="true">⌕</span>
                    <input id="episode-search" name="q" value="{{ $search }}" placeholder="Episode title or filename..." autocomplete="off">
                    @if ($search !== '')
                        <a class="clear-search" href="{{ route('home') }}" aria-label="Clear search">×</a>
                    @endif
                </form>
            </div>

            @if ($episodes->isNotEmpty())
                <div class="episode-grid">
                    @foreach ($episodes as $episode)
                        @php
                            $progress = $episode->watchProgress->first();
                            $duration = (float) ($progress?->duration_seconds ?? 0);
                            $percent = $duration > 0 ? min(100, (int) round($progress->position_seconds / $duration * 100)) : 0;
                        @endphp
                        <a class="episode-card" href="{{ route('episodes.show', $episode) }}">
                            <span class="episode-art">
                                <img src="{{ route('episodes.poster', $episode) }}" alt="" loading="lazy">
                                <span class="episode-art-number">S{{ str_pad((string) $episode->season_number, 2, '0', STR_PAD_LEFT) }} · E{{ str_pad((string) $episode->episode_number, 2, '0', STR_PAD_LEFT) }}</span>
                                <span class="episode-play" aria-hidden="true">▶</span>
                            </span>
                            <span class="episode-card-meta">
                                <span class="episode-title">{{ $episode->title }}</span>
                                <span class="episode-subtitle">Season {{ $episode->season_number }} · Episode {{ $episode->episode_number }}</span>
                                @if ($percent > 0 && $progress?->completed_at === null)
                                    <span class="progress-track"><span style="width: {{ $percent }}%"></span></span>
                                @endif
                            </span>
                        </a>
                    @endforeach
                </div>
            @else
                <div class="empty-state">
                    <div class="empty-icon" aria-hidden="true">✳</div>
                    @if ($search !== '')
                        <h3>No episodes match that search.</h3>
                        <p>Try a different title, filename, or open a season to browse its available episodes.</p>
                    @else
                        <h3>Your library is ready when you are.</h3>
                        <p>No video files are indexed yet. Add your MP4s to the matching season folder, then run discovery to index each episode and generate its cover. FFmpeg is required for automatic covers.</p>
                        <code>php artisan friends:discover-episodes</code>
                        <span class="empty-hint">Files stay private in <b>storage/app/private/friends/Season 01–10</b>.</span>
                    @endif
                </div>
            @endif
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
