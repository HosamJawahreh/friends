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

        <section class="content-section movie-library" id="movies">
            <div class="section-heading library-heading">
                <div>
                    <div class="eyebrow">{{ $search !== '' ? 'MOVIE RESULTS' : 'YOUR PRIVATE MOVIE COLLECTION' }}</div>
                    <h2>Movies</h2>
                </div>
                <a class="section-link" href="{{ route('movies.index', $search !== '' ? ['q' => $search] : []) }}">
                    {{ $search !== '' ? 'See all results' : 'Browse all movies' }} <span aria-hidden="true">→</span>
                </a>
            </div>

            @if ($movies->isNotEmpty())
                <div class="movie-grid">
                    @foreach ($movies as $movie)
                        @include('movies.partials.card', ['movie' => $movie])
                    @endforeach
                </div>
            @elseif ($search !== '')
                <div class="empty-state movie-empty-state">
                    <span class="empty-icon" aria-hidden="true">▶</span>
                    <h3>No movies match this search.</h3>
                    <p>Try a different title, description, or filename.</p>
                </div>
            @else
                <div class="empty-state movie-empty-state">
                    <span class="empty-icon" aria-hidden="true">▶</span>
                    <h3>Your movie night starts here.</h3>
                    <p>Movies added by your family will appear here automatically.</p>
                    @can('manage-users')
                        <a class="button button-secondary" href="{{ route('admin.movies.index') }}">Add a movie <span aria-hidden="true">→</span></a>
                    @endcan
                </div>
            @endif
        </section>

        <section class="content-section episode-library" id="library-search">
            <div class="section-heading library-heading">
                <div>
                    <div class="eyebrow">FRIENDS EPISODES · MOVIES</div>
                    <h2>Search the library</h2>
                </div>
                <form class="search-form" method="GET" action="{{ route('home') }}" role="search">
                    <label class="sr-only" for="episode-search">Search Friends episodes and movies</label>
                    <span aria-hidden="true">⌕</span>
                    <input id="episode-search" name="q" value="{{ $search }}" placeholder="Episode, movie, or filename..." autocomplete="off">
                    @if ($search !== '')
                        <a class="clear-search" href="{{ route('home') }}" aria-label="Clear search">×</a>
                    @endif
                </form>
            </div>

            @if ($episodes->isNotEmpty())
                <div class="section-heading">
                    <div>
                        <div class="eyebrow">FRIENDS SERIES</div>
                        <h3>Episodes</h3>
                    </div>
                </div>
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
            @elseif ($search !== '')
                <div class="empty-state">
                    <div class="empty-icon" aria-hidden="true">✳</div>
                    <h3>No Friends episodes match that search.</h3>
                    <p>Try a different title or filename, or browse by season above.</p>
                </div>
            @elseif ($selectedSeason === null)
                <div class="empty-state">
                    <div class="empty-icon" aria-hidden="true">✳</div>
                    <h3>Browse Friends by season.</h3>
                    <p>Choose a season above or search for a Friends episode or movie.</p>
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
