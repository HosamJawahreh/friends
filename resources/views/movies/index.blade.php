@extends('layouts.app')

@section('title', 'Friends Library')

@section('content')
    <div class="page-shell movies-page">
        @if (session('status'))
            <div class="library-studio-status" data-home-import-status role="status">{{ session('status') }}</div>
        @endif
        @if ($continueWatching !== null)
            <section class="home-continue-strip" aria-labelledby="continue-watching-heading">
                <div class="home-continue-copy">
                    <div class="eyebrow" id="continue-watching-heading">Continue Watching</div>
                    <strong>{{ $continueWatching['title'] }}</strong>
                    <span>{{ $continueWatching['subtitle'] }}</span>
                </div>
                <a class="home-continue-art" href="{{ $continueWatching['url'] }}" aria-label="Continue {{ $continueWatching['title'] }}">
                    <img src="{{ $continueWatching['poster_url'] }}" alt="" loading="lazy">
                    @if ($continueWatching['percent'] > 0)
                        <span class="home-continue-progress"><span style="width: {{ $continueWatching['percent'] }}%"></span></span>
                    @endif
                </a>
                <a class="home-continue-action" href="{{ $continueWatching['url'] }}">Continue <span aria-hidden="true">→</span></a>
            </section>
        @endif
        <section class="content-section movie-library" aria-labelledby="movie-library-heading">
            <div class="section-heading library-heading">
                <div>
                    <div class="eyebrow">YOUR LIBRARY</div>
                    <h2 id="movie-library-heading">{{ $type === 'all' ? __('Browse') : ($type === 'movies' ? __('Movies') : __('Series')) }}</h2>
                </div>
                <form class="search-form home-library-search" method="GET" action="{{ route('home') }}" role="search"
                      data-live-search data-current-query="{{ $search }}">
                    <input type="hidden" name="type" value="{{ $type }}">
                    <label class="sr-only" for="movie-search">{{ __('Search your library') }}</label>
                    <span aria-hidden="true">⌕</span>
                    <input id="movie-search" name="q" value="{{ $search }}" maxlength="100" placeholder="{{ __('Search movies and series...') }}" autocomplete="off">
                    @if ($search !== '')
                        <a class="clear-search" href="{{ route('home', ['type' => $type]) }}" aria-label="Clear search">×</a>
                    @endif
                    <button class="home-search-submit" type="submit">Search</button>
                    @can('add-movies')
                        <span hidden data-home-movie-search-url="{{ route('admin.library.movies.source-search') }}"></span>
                    @endcan
                    @can('add-series')
                        <span hidden data-home-series-search-url="{{ route('admin.library.series.import.search') }}"></span>
                        <span hidden data-home-series-studio-url="{{ route('admin.library.series.create') }}"></span>
                    @endcan
                </form>
            </div>
            <p id="library-search-feedback" class="library-search-feedback sr-only" data-search-feedback role="status" aria-live="polite"></p>

            <nav class="library-filter-tabs" aria-label="Filter library">
                @foreach (['all' => __('All'), 'movies' => __('Movies'), 'series' => __('Series')] as $filter => $label)
                    <a href="{{ route('home', ['type' => $filter, 'q' => $search ?: null]) }}"
                       class="{{ $type === $filter ? 'is-active' : '' }}"
                       @if ($type === $filter) aria-current="page" @endif>
                        {{ $label }}
                    </a>
                @endforeach
            </nav>

            <div data-library-results>
                @if ($items->isNotEmpty())
                    <div class="movie-grid">
                        @foreach ($items as $item)
                            @include('movies.partials.library-card', ['item' => $item])
                        @endforeach
                    </div>

                    @if ($items->hasPages())
                        <nav class="library-pagination" aria-label="Library pagination">
                            <span class="library-pagination-summary">
                                {{ __('Showing') }} {{ $items->firstItem() }}&ndash;{{ $items->lastItem() }}
                            </span>
                            <div class="library-pagination-controls">
                                @if ($items->previousPageUrl())
                                    <a href="{{ $items->previousPageUrl() }}" rel="prev">{{ __('Previous') }}</a>
                                @else
                                    <span aria-disabled="true">{{ __('Previous') }}</span>
                                @endif
                                <span class="library-pagination-current" aria-current="page">{{ __('Page') }} {{ $items->currentPage() }}</span>
                                @if ($items->nextPageUrl())
                                    <a href="{{ $items->nextPageUrl() }}" rel="next">{{ __('Next') }}</a>
                                @else
                                    <span aria-disabled="true">{{ __('Next') }}</span>
                                @endif
                            </div>
                        </nav>
                    @endif
                @else
                    <div class="empty-state movie-empty-state">
                        <span class="empty-icon" aria-hidden="true">▶</span>
                        <div class="eyebrow">{{ $search !== '' ? __('NO MATCHES THIS TIME') : __('READY WHEN YOU ARE') }}</div>
                        <h3>{{ $search !== '' ? 'No results found' : ($type === 'movies' ? __('Your movie night starts here.') : __('No series have been added yet.')) }}</h3>
                        <p>
                            {{ $search !== ''
                                ? 'Try a shorter title or add it to Friends Library.'
                                : ($type === 'movies'
                                    ? __('Movies added by your family will appear here.')
                                    : __('Series added by your family will appear here with their seasons and episodes.')) }}
                        </p>
                        @can('manage-users')
                            @if ($search === '')
                                <a class="button button-secondary" href="{{ route('admin.library.index') }}">{{ __('Open Library Studio') }} <span aria-hidden="true">→</span></a>
                            @endif
                        @endcan
                        @if ($search !== '')
                            <noscript>
                            <div class="home-library-import-actions home-library-import-actions--empty">
                                <a class="button button-primary" href="{{ route('admin.library.movies.source-search', ['title' => $search]) }}">Add a movie <span aria-hidden="true">＋</span></a>
                                <a class="button button-secondary" href="{{ route('admin.library.series.import.search', ['query' => $search]) }}">Add a series <span aria-hidden="true">＋</span></a>
                            </div>
                            </noscript>
                        @endif
                    </div>
                @endif
            </div>
        </section>
        <section class="home-source-search" data-home-source-search aria-label="More search results" hidden>
            <div class="movie-search-loading" data-home-source-loading role="status" aria-live="polite" hidden>
                <span class="video-loading-dots" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span>
                <span class="movie-search-loading-copy">
                    <strong data-home-source-loading-title>Searching available sources</strong>
                    <small data-home-source-loading-detail>Checking movie and series catalogs. You can review matches before starting a download.</small>
                </span>
            </div>
            <p class="home-source-search-message" data-home-source-message role="status" aria-live="polite" hidden></p>
            <div data-source-search-results></div>
            <div data-series-search-results></div>
        </section>
    </div>
@endsection
