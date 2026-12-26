@extends('layouts.app')

@section('title', 'Movie Studio')

@section('content')
    @php
        $activeMovieStudioTab = request()->query('tab', 'find');
        $activeMovieStudioTab = in_array($activeMovieStudioTab, ['find', 'upload', 'collection'], true)
            ? $activeMovieStudioTab
            : 'find';
        if (! auth()->user()->can('manage-users')) {
            $activeMovieStudioTab = 'find';
        }
    @endphp

    <div class="page-shell upload-page library-studio-page @can('manage-users') admin-dashboard-shell @endcan">
        @can('manage-users')
            @include('admin.partials.sidebar')
        @endcan
        <div class="admin-dashboard-content">
        @can('manage-users')
            <a class="back-link" href="{{ route('admin.library.index') }}"><span aria-hidden="true">←</span> Library Studio</a>
        @else
            <a class="back-link" href="{{ route('home') }}"><span aria-hidden="true">←</span> Library</a>
        @endcan

        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE LIBRARY · MOVIE STUDIO</div>
            <h1>Movies</h1>
            @can('manage-users')
                <p>Find a movie to download, add a movie to your collection, or manage the movies you already have.</p>
            @endcan
        </section>

        @if (session('status'))
            <div class="library-studio-status" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="library-studio-status" role="alert">{{ $errors->first() }}</div>
        @endif

        <div class="library-studio-column library-studio-single-column">
            <div class="studio-tabs" data-studio-tabs>
                <div class="studio-tab-list" role="tablist" aria-label="Movie studio sections">
                    @can('manage-users')
                    <button class="studio-tab" id="movie-studio-tab-find" type="button" role="tab"
                            aria-controls="movie-studio-panel-find" aria-selected="{{ $activeMovieStudioTab === 'find' ? 'true' : 'false' }}"
                            tabindex="{{ $activeMovieStudioTab === 'find' ? '0' : '-1' }}" data-studio-tab="find">
                        Find movies
                    </button>
                    @endcan
                    @can('manage-users')
                    <button class="studio-tab" id="movie-studio-tab-upload" type="button" role="tab"
                            aria-controls="movie-studio-panel-upload" aria-selected="{{ $activeMovieStudioTab === 'upload' ? 'true' : 'false' }}"
                            tabindex="{{ $activeMovieStudioTab === 'upload' ? '0' : '-1' }}" data-studio-tab="upload">
                        Add a movie
                    </button>
                    @endcan
                    @can('manage-users')
                    <button class="studio-tab" id="movie-studio-tab-collection" type="button" role="tab"
                            aria-controls="movie-studio-panel-collection" aria-selected="{{ $activeMovieStudioTab === 'collection' ? 'true' : 'false' }}"
                            tabindex="{{ $activeMovieStudioTab === 'collection' ? '0' : '-1' }}" data-studio-tab="collection">
                        Movies
                    </button>
                    @endcan
                </div>

                <section class="studio-panel" id="movie-studio-panel-find" role="tabpanel"
                         aria-labelledby="movie-studio-tab-find" tabindex="0" data-studio-panel="find"
                         @if ($activeMovieStudioTab !== 'find') hidden @endif>
                    <section class="admin-panel library-managed-panel movie-source-panel">
                        <div class="movie-source-heading">
                            <div>
                                <div class="eyebrow"><span class="eyebrow-dot"></span> SOURCE SEARCH</div>
                                <h2>Find movie details</h2>
                            </div>
                            <span class="movie-source-badges" aria-label="Movie search">SEARCH</span>
                        </div>
                        @can('manage-users')
                            <p class="movie-source-description">Search movie sources directly from this server. Imports run independently and become playable after FFprobe and FFmpeg verify and store the media file.</p>
                        @endcan
                        <form method="GET" action="{{ route('admin.library.movies.source-search') }}" class="movie-source-form"
                              data-auto-search="{{ $sourceTitle !== '' ? 'true' : 'false' }}">
                            <label for="source-movie-title">Movie title</label>
                            <div class="movie-source-search-control">
                                <span class="movie-source-search-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none">
                                        <circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="1.7" />
                                        <path d="m16 16 4.2 4.2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" />
                                    </svg>
                                </span>
                                <input id="source-movie-title" name="title" value="{{ $sourceTitle }}" maxlength="100" minlength="3" required autocomplete="off" placeholder="e.g. The Equalizer">
                                <button class="movie-source-submit" type="submit">
                                    <span>Find movie</span>
                                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                        <path d="M4 10h11m-4-4 4 4-4 4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
                                    </svg>
                                </button>
                            </div>
                            @can('manage-users')
                                <p class="movie-source-hint">Choose a result and quality. The library resolves and imports the video directly on this server.</p>
                            @endcan
                            <div class="movie-search-loading" data-movie-search-loading role="status" aria-live="polite" aria-atomic="true" hidden>
                                <span class="video-loading-dots" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span>
                                <span class="movie-search-loading-copy">
                                    <strong data-movie-search-title data-default-text="Searching movie sources">
                                        Searching movie source
                                    </strong>
                                    <small data-movie-search-detail data-default-text="Checking available sources and verifying matching movies.">
                                        Checking the selected movie source.
                                    </small>
                                </span>
                            </div>
                        </form>
                    </section>
                    <div class="source-search-inline-results" data-source-search-results aria-live="polite"></div>
                    @include('admin.library.partials.movie-imports')
                </section>

                @can('manage-users')
                <section class="studio-panel" id="movie-studio-panel-upload" role="tabpanel"
                         aria-labelledby="movie-studio-tab-upload" tabindex="0" data-studio-panel="upload"
                         @if ($activeMovieStudioTab !== 'upload') hidden @endif>
                    @include('admin.episodes.partials.upload-form', ['kind' => 'movie'])
                </section>
                @endcan

                @can('manage-users')
                <section class="studio-panel" id="movie-studio-panel-collection" role="tabpanel"
                         aria-labelledby="movie-studio-tab-collection" tabindex="0" data-studio-panel="collection"
                         @if ($activeMovieStudioTab !== 'collection') hidden @endif>
                    <section class="admin-panel library-managed-panel">
                        <div class="library-managed-toolbar">
                            <div class="section-heading">
                                <div>
                                    <div class="eyebrow">IN YOUR COLLECTION</div>
                                    <h2>Movies <span class="admin-count" data-library-count>{{ $movies->total() }}</span></h2>
                                </div>
                            </div>
                            <form class="search-form library-managed-search" method="GET" action="{{ route('admin.library.movies.create', ['tab' => 'collection']) }}"
                                  role="search" data-live-search data-current-query="{{ $search }}">
                                <label class="sr-only" for="managed-movie-search">Search managed movies</label>
                                <span aria-hidden="true">⌕</span>
                                <input id="managed-movie-search" name="q" value="{{ $search }}" maxlength="100" placeholder="Search movies..." autocomplete="off">
                                @if ($search !== '')
                                    <a class="clear-search" href="{{ route('admin.library.movies.create', ['tab' => 'collection']) }}" aria-label="Clear movie search">×</a>
                                @endif
                                <input type="hidden" name="tab" value="collection">
                            </form>
                        </div>
                        <p class="library-search-feedback sr-only" data-search-feedback role="status" aria-live="polite"></p>

                        <div data-library-results>
                            @if ($movies->isNotEmpty())
                                <ul class="library-managed-list">
                                    @foreach ($movies as $movie)
                                        <li class="library-managed-row">
                                            <span class="library-managed-art"><img src="{{ route('movies.poster', ['movie' => $movie, 'library' => 1]) }}" alt="" loading="lazy"></span>
                                            <span class="library-managed-copy">
                                                <strong>{{ $movie->title }}</strong>
                                                @if ($movie->description)
                                                    <small>{{ $movie->description }}</small>
                                                @endif
                                                <small>{{ $movie->filename }}</small>
                                            </span>
                                            <span class="library-managed-actions">
                                                <span class="library-managed-kind">MOVIE</span>
                                                <form method="POST" action="{{ route('admin.library.movies.prepare', $movie) }}">
                                                    @csrf
                                                    <button class="text-button" type="submit">Prepare for browser <span aria-hidden="true">↻</span></button>
                                                </form>
                                                <a class="text-button" href="{{ route('admin.library.movies.edit', $movie) }}">Edit <span aria-hidden="true">↗</span></a>
                                                <form method="POST" action="{{ route('admin.library.movies.destroy', $movie) }}" onsubmit="return confirm('Delete this movie and keep its private media files?')">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button class="text-button" type="submit">Delete <span aria-hidden="true">×</span></button>
                                                </form>
                                            </span>
                                        </li>
                                    @endforeach
                                </ul>
                                @if ($movies->hasPages())
                                    <nav class="library-pagination" aria-label="Movie pagination">
                                        <span class="library-pagination-summary">
                                            Showing {{ $movies->firstItem() }}&ndash;{{ $movies->lastItem() }} of {{ $movies->total() }} movies
                                        </span>
                                        <div class="library-pagination-controls">
                                            @if ($movies->previousPageUrl())
                                                <a href="{{ $movies->previousPageUrl() }}" rel="prev">Previous</a>
                                            @else
                                                <span aria-disabled="true">Previous</span>
                                            @endif
                                            <span class="library-pagination-current" aria-current="page">Page {{ $movies->currentPage() }}</span>
                                            @if ($movies->nextPageUrl())
                                                <a href="{{ $movies->nextPageUrl() }}" rel="next">Next</a>
                                            @else
                                                <span aria-disabled="true">Next</span>
                                            @endif
                                        </div>
                                    </nav>
                                @endif
                            @else
                                <p class="library-studio-empty">
                                    {{ $search !== '' ? 'No movies match your search.' : 'Your uploaded movies will appear here.' }}
                                </p>
                            @endif
                        </div>
                    </section>
                </section>
                @endcan
            </div>
        </div>
        </div>
    </div>
@endsection
