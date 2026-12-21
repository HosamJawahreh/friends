@extends('layouts.app')

@section('title', 'Add a Movie')

@section('content')
    <div class="page-shell upload-page library-studio-page">
        <a class="back-link" href="{{ route('admin.library.index') }}"><span aria-hidden="true">←</span> Library Studio</a>

        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE LIBRARY · MOVIE STUDIO</div>
            <h1>Add a <em>movie.</em></h1>
            <p>Add one movie at a time with its title, a short description, and optional poster. A movie can be up to 2 GB; uploads are chunked and can resume after an interruption.</p>
        </section>

        @if (session('status'))
            <div class="library-studio-status" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="library-studio-status" role="alert">{{ $errors->first() }}</div>
        @endif

        <div class="library-studio-column library-studio-single-column">
            <section class="admin-panel library-managed-panel movie-source-panel">
                <div class="movie-source-heading">
                    <div>
                        <div class="eyebrow"><span class="eyebrow-dot"></span> SOURCE SEARCH</div>
                        <h2>Find a movie to import</h2>
                    </div>
                    <ul class="movie-source-badges" aria-label="Available movie sources">
                        <li>FaselHD</li>
                        <li>EgyDead</li>
                    </ul>
                </div>
                <p class="movie-source-description">Search by title; adding the release year can help find the right version. Review the poster before starting an import.</p>
                @unless ($importToolsReady)
                    <p class="movie-source-readiness" role="alert">Import search needs Node.js, a local browser or remote Chromium CDP connection, FFmpeg and FFprobe.</p>
                @endunless
                @if ($importToolsReady && ! $importBrowserHeaded)
                    <p class="movie-source-readiness" role="status">The local browser will run headlessly. You can configure a remote Chromium connection with MOVIE_SOURCE_CDP_URL.</p>
                @endif
                <form method="GET" action="{{ route('admin.library.movies.source-search') }}" class="movie-source-form">
                    <label for="source-movie-title">Movie title or year</label>
                    <div class="movie-source-search-control">
                        <span class="movie-source-search-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none">
                                <circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="1.7" />
                                <path d="m16 16 4.2 4.2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" />
                            </svg>
                        </span>
                        <input id="source-movie-title" name="title" maxlength="100" minlength="3" required autocomplete="off" placeholder="e.g. The Matrix 1999">
                        <button class="movie-source-submit" type="submit">
                            <span>Find movie</span>
                            <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                <path d="M4 10h11m-4-4 4 4-4 4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </button>
                    </div>
                    <p class="movie-source-hint">Searches FaselHD first, then EgyDead.</p>
                </form>
                @if ($imports->isNotEmpty())
                    <h3>Recent imports</h3>
                    <a class="text-button" href="{{ route('admin.library.movies.create') }}">Refresh status ↻</a>
                    <ul class="library-managed-list">
                        @foreach ($imports as $import)
                            <li class="library-managed-row">
                                <span class="library-managed-copy"><strong>{{ $import->title }}</strong><small>{{ $import->source }} · {{ ucfirst($import->status) }}</small>
                                    @if ($import->error)<small>{{ $import->error }}</small>@endif
                                </span>
                                @if ($import->movie_id)<a class="text-button" href="{{ route('admin.library.movies.show', $import->movie_id) }}">View →</a>@endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
            @include('admin.episodes.partials.upload-form', ['kind' => 'movie'])

            <section class="admin-panel library-managed-panel">
                <div class="library-managed-toolbar">
                    <div class="section-heading">
                        <div>
                            <div class="eyebrow">IN YOUR COLLECTION</div>
                            <h2>Movies <span class="admin-count" data-library-count>{{ $movies->total() }}</span></h2>
                        </div>
                    </div>
                    <form class="search-form library-managed-search" method="GET" action="{{ route('admin.library.movies.create') }}"
                          role="search" data-live-search data-current-query="{{ $search }}">
                        <label class="sr-only" for="managed-movie-search">Search managed movies</label>
                        <span aria-hidden="true">⌕</span>
                        <input id="managed-movie-search" name="q" value="{{ $search }}" maxlength="100" placeholder="Search movies..." autocomplete="off">
                        @if ($search !== '')
                            <a class="clear-search" href="{{ route('admin.library.movies.create') }}" aria-label="Clear movie search">×</a>
                        @endif
                    </form>
                </div>
                <p class="library-search-feedback sr-only" data-search-feedback role="status" aria-live="polite"></p>

                <div data-library-results>
                    @if ($movies->isNotEmpty())
                        <ul class="library-managed-list">
                            @foreach ($movies as $movie)
                                <li class="library-managed-row">
                                    <span class="library-managed-art"><img src="{{ route('movies.poster', $movie) }}" alt="" loading="lazy"></span>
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
                                        <a class="text-button" href="{{ route('admin.library.movies.show', $movie) }}">View <span aria-hidden="true">→</span></a>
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
        </div>
    </div>
@endsection
