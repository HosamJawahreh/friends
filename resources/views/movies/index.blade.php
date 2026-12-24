@extends('layouts.app')

@section('title', 'Friends TV')

@section('content')
    <div class="page-shell movies-page">
        <section class="movies-heading">
            <div>
                <div class="eyebrow"><span class="eyebrow-dot"></span> YOUR PRIVATE ENTERTAINMENT LIBRARY</div>
                <h1>Friends <em>TV</em></h1>
                <p><em>A little place for the movies and series we love.</em></p>
            </div>
            @can('manage-users')
                <a class="button button-primary" href="{{ route('admin.library.index') }}">Manage library <span aria-hidden="true">↑</span></a>
            @endcan
            @can('add-movies')
                <a class="button button-primary" href="{{ route('admin.library.movies.create') }}">Add new Movie <span aria-hidden="true">＋</span></a>
            @endcan
        </section>

        @can('add-movies')
            <section class="library-inline-source-search" aria-labelledby="inline-source-search-heading">
                <div class="library-inline-source-heading">
                    <div>
                        <div class="eyebrow">ADD SOMETHING NEW</div>
                        <h2 id="inline-source-search-heading">Find a movie</h2>
                    </div>
                </div>
                <form method="GET" action="{{ route('friends-library.source-search') }}" class="library-inline-source-form" data-inline-movie-source-form>
                    <label class="sr-only" for="friends-library-source-title">Movie title</label>
                    <input id="friends-library-source-title" name="title" minlength="3" maxlength="100" required autocomplete="off" placeholder="Search for a movie…">
                    <button type="submit">Find movie <span aria-hidden="true">→</span></button>
                </form>
                <div class="library-inline-source-status" data-inline-source-status role="status" hidden></div>
                <div class="library-inline-source-results" data-source-search-results></div>
            </section>
        @endcan

        <section class="content-section movie-library" aria-labelledby="movie-library-heading">
            <div class="section-heading library-heading">
                <div>
                    <div class="eyebrow">PICK SOMETHING TO WATCH</div>
                    <h2 id="movie-library-heading">{{ $type === 'movies' ? 'Movies' : ($type === 'series' ? 'Series' : 'Your library') }}</h2>
                </div>
                <form class="search-form" method="GET" action="{{ route('friends-library.index') }}" role="search"
                      data-live-search data-current-query="{{ $search }}">
                    <input type="hidden" name="type" value="{{ $type }}">
                    <label class="sr-only" for="movie-search">Search your library</label>
                    <span aria-hidden="true">⌕</span>
                    <input id="movie-search" name="q" value="{{ $search }}" maxlength="100" placeholder="Search movies and series..." autocomplete="off">
                    @if ($search !== '')
                        <a class="clear-search" href="{{ route('friends-library.index', ['type' => $type]) }}" aria-label="Clear search">×</a>
                    @endif
                </form>
            </div>
            <p id="library-search-feedback" class="library-search-feedback sr-only" data-search-feedback role="status" aria-live="polite"></p>

            <nav class="library-filter-tabs" aria-label="Filter library">
                @foreach (['all' => 'All', 'movies' => 'Movies', 'series' => 'Series'] as $filter => $label)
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
                                    <span aria-disabled="true">Previous</span>
                                @endif
                                <span class="library-pagination-current" aria-current="page">Page {{ $items->currentPage() }}</span>
                                @if ($items->nextPageUrl())
                                    <a href="{{ $items->nextPageUrl() }}" rel="next">Next</a>
                                @else
                                    <span aria-disabled="true">Next</span>
                                @endif
                            </div>
                        </nav>
                    @endif
                @else
                    <div class="empty-state movie-empty-state">
                        <span class="empty-icon" aria-hidden="true">▶</span>
                        <div class="eyebrow">{{ $search !== '' ? 'NO MATCHES THIS TIME' : 'READY WHEN YOU ARE' }}</div>
                        <h3>{{ $search !== '' ? 'Nothing found in your library.' : ($type === 'movies' ? 'Your movie night starts here.' : 'No series have been added yet.') }}</h3>
                        <p>
                            {{ $search !== ''
                                ? 'Try another title or filename.'
                                : ($type === 'movies'
                                    ? 'Movies added by your family will appear here.'
                                    : 'Series added by your family will appear here with their seasons and episodes.') }}
                        </p>
                        @can('manage-users')
                            @if ($search === '')
                                <a class="button button-secondary" href="{{ route('admin.library.index') }}">Open Library Studio <span aria-hidden="true">→</span></a>
                            @endif
                        @endcan
                    </div>
                @endif
            </div>
        </section>
    </div>
@endsection
