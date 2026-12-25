@extends('layouts.app')

@section('title', 'Friends Library')

@section('content')
    <div class="page-shell movies-page">
        <section class="movies-heading">
            <div>
                <div class="eyebrow"><span class="eyebrow-dot"></span> {{ __('YOUR ENTERTAINMENT LIBRARY') }}</div>
                <h1>{{ __('Library') }}</h1>
                <p><em>{{ __('A little place for the movies and series we love.') }}</em></p>
            </div>
            @can('manage-users')
                <a class="button button-primary" href="{{ route('admin.library.index') }}">{{ __('Manage library') }} <span aria-hidden="true">↑</span></a>
            @endcan
        </section>

        <section class="content-section movie-library" aria-labelledby="movie-library-heading">
            <div class="section-heading library-heading">
                <div>
                    <div class="eyebrow">{{ __('PICK SOMETHING TO WATCH') }}</div>
                    @if ($type !== 'all')
                        <h2 id="movie-library-heading">{{ $type === 'movies' ? __('Movies') : __('Series') }}</h2>
                    @endif
                </div>
                <form class="search-form" method="GET" action="{{ route('friends-library.index') }}" role="search"
                      data-live-search data-current-query="{{ $search }}">
                    <input type="hidden" name="type" value="{{ $type }}">
                    <label class="sr-only" for="movie-search">{{ __('Search your library') }}</label>
                    <span aria-hidden="true">⌕</span>
                    <input id="movie-search" name="q" value="{{ $search }}" maxlength="100" placeholder="{{ __('Search movies and series...') }}" autocomplete="off">
                    @if ($search !== '')
                        <a class="clear-search" href="{{ route('friends-library.index', ['type' => $type]) }}" aria-label="Clear search">×</a>
                    @endif
                </form>
            </div>
            <p id="library-search-feedback" class="library-search-feedback sr-only" data-search-feedback role="status" aria-live="polite"></p>

            <nav class="library-filter-tabs" aria-label="Filter library">
                @foreach (['all' => __('All'), 'movies' => __('Movies'), 'series' => __('Series')] as $filter => $label)
                    <a href="{{ route('friends-library.index', ['type' => $filter, 'q' => $search ?: null]) }}"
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
                                Showing {{ $items->firstItem() }}&ndash;{{ $items->lastItem() }}
                            </span>
                            <div class="library-pagination-controls">
                                @if ($items->previousPageUrl())
                                    <a href="{{ $items->previousPageUrl() }}" rel="prev">Previous</a>
                                @else
                                    <span aria-disabled="true">{{ __('Previous') }}</span>
                                @endif
                                <span class="library-pagination-current" aria-current="page">{{ __('Page') }} {{ $items->currentPage() }}</span>
                                @if ($items->nextPageUrl())
                                    <a href="{{ $items->nextPageUrl() }}" rel="next">Next</a>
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
                    </div>
                @endif
            </div>
        </section>
    </div>
@endsection
