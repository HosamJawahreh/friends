@extends('layouts.app')

@section('title', 'Friends Library')

@section('content')
    <div class="page-shell movies-page">
        @if ($continueWatching !== null)
            <section class="home-continue-strip" aria-labelledby="continue-watching-heading">
                <div class="home-continue-copy">
                    <div class="eyebrow" id="continue-watching-heading">{{ __('CONTINUE WATCHING') }}</div>
                    <strong>{{ $continueWatching['title'] }}</strong>
                    <span>{{ $continueWatching['subtitle'] }}</span>
                </div>
                <a class="home-continue-art" href="{{ $continueWatching['url'] }}" aria-label="{{ __('Continue') }} {{ $continueWatching['title'] }}">
                    <img src="{{ $continueWatching['poster_url'] }}" alt="" loading="lazy">
                    <span class="home-continue-play" aria-hidden="true">▶</span>
                    @if ($continueWatching['percent'] > 0)
                        <span class="home-continue-progress"><span style="width: {{ $continueWatching['percent'] }}%"></span></span>
                    @endif
                </a>
                <a class="home-continue-action" href="{{ $continueWatching['url'] }}">{{ __('Continue') }} <span aria-hidden="true">→</span></a>
            </section>
        @endif

        <section class="content-section movie-library" aria-labelledby="movie-library-heading">
            <div class="section-heading library-heading">
                <div>
                    <div class="eyebrow">YOUR LIBRARY</div>
                    <h2 id="movie-library-heading">{{ $type === 'all' ? __('Browse') : ($type === 'movies' ? __('Movies') : __('Series')) }}</h2>
                </div>
                <form class="search-form" method="GET" action="{{ route('home') }}" role="search"
                      data-live-search data-current-query="{{ $search }}">
                    <input type="hidden" name="type" value="{{ $type }}">
                    <label class="sr-only" for="movie-search">{{ __('Search your library') }}</label>
                    <span aria-hidden="true">⌕</span>
                    <input id="movie-search" name="q" value="{{ $search }}" maxlength="100" placeholder="{{ __('Search movies and series...') }}" autocomplete="off">
                    @if ($search !== '')
                        <a class="clear-search" href="{{ route('home', ['type' => $type]) }}" aria-label="Clear search">×</a>
                    @endif
                </form>
                <div class="home-library-import-actions">
                    <a class="text-button" href="{{ route('admin.library.movies.source-search', ['title' => $search ?: null]) }}">Find a movie <span aria-hidden="true">→</span></a>
                    <a class="text-button" href="{{ route('admin.library.series.import.search', ['query' => $search ?: null]) }}">Find a series <span aria-hidden="true">→</span></a>
                </div>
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
                        <h3>{{ $search !== '' ? __('Nothing found in your library.') : ($type === 'movies' ? __('Your movie night starts here.') : __('No series have been added yet.')) }}</h3>
                        <p>
                            {{ $search !== ''
                                ? __('Try another title or filename.')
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
                            <div class="home-library-import-actions home-library-import-actions--empty">
                                <a class="button button-secondary" href="{{ route('admin.library.movies.source-search', ['title' => $search]) }}">Find this movie <span aria-hidden="true">→</span></a>
                                <a class="button button-secondary" href="{{ route('admin.library.series.import.search', ['query' => $search]) }}">Find this series <span aria-hidden="true">→</span></a>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        </section>
    </div>
@endsection
