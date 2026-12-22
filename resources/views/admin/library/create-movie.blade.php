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
                        <h2>Find a movie to download</h2>
                    </div>
                    <ul class="movie-source-badges" aria-label="Available movie sources">
                        <li>FaselHD</li>
                        <li>EgyDead</li>
                        <li>Internet Archive</li>
                    </ul>
                </div>
                <p class="movie-source-description">Search by title, confirm the poster, then download the verified file directly into your library.</p>
                <p class="movie-source-readiness" role="status">Browser: {{ $importReadiness['browser_mode'] }}.</p>
                @if ($importReadiness['missing'] !== [])
                    <p class="movie-source-readiness" role="alert">Import setup needs attention: {{ implode(' ', $importReadiness['missing']) }}</p>
                @endif
                <form method="GET" action="{{ route('admin.library.movies.source-search') }}" class="movie-source-form">
                    <label for="source-movie-title">Movie title</label>
                    <div class="movie-source-search-control">
                        <span class="movie-source-search-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none">
                                <circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="1.7" />
                                <path d="m16 16 4.2 4.2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" />
                            </svg>
                        </span>
                        <input id="source-movie-title" name="title" maxlength="100" minlength="3" required autocomplete="off" placeholder="e.g. The Equalizer">
                        <button class="movie-source-submit" type="submit">
                            <span>Find movie</span>
                            <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                <path d="M4 10h11m-4-4 4 4-4 4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </button>
                    </div>
                    <p class="movie-source-hint">Choose a match to download it directly to the library. Progress appears below.</p>
                </form>
                @if ($imports->isNotEmpty())
                    <h3>Recent downloads</h3>
                    <a class="text-button" href="{{ route('admin.library.movies.create') }}">Refresh status ↻</a>
                    <p class="movie-import-poll-error" data-import-poll-error role="status" hidden></p>
                    <ul class="library-managed-list" data-source-imports data-status-url="{{ route('admin.library.movies.imports.status') }}">
                        @foreach ($imports as $import)
                            <li class="library-managed-row" data-source-import-id="{{ $import->id }}" data-import-status="{{ $import->status }}">
                                <span class="library-managed-copy"><strong>{{ $import->title }}</strong><small>{{ $import->source }} · <span data-import-phase>{{ $import->phase ?? ucfirst($import->status) }}</span></small>
                                    <span class="upload-overall" style="display:block;margin-top:8px">
                                        <span class="upload-overall-heading"><span data-import-bytes>{{ $import->downloaded_bytes ? number_format($import->downloaded_bytes / 1048576, 1).' MB downloaded' : match ($import->status) { 'starting' => 'Starting direct download...', 'queued' => 'Waiting to start', 'failed' => 'Download failed', 'complete' => 'Download complete', 'publishing' => 'Saving to library', default => 'Preparing download' } }}</span><strong data-import-percent>{{ $import->progress_percent ?? 0 }}%</strong></span>
                                        <span class="upload-progress-track" role="progressbar" aria-label="Import progress for {{ $import->title }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $import->progress_percent ?? 0 }}"><span style="width:{{ $import->progress_percent ?? 0 }}%" data-import-bar></span></span>
                                    </span>
                                    <small data-import-error>{{ $import->error }}</small>
                                    <small data-import-start-warning>@if ($import->status === 'starting' && $import->updated_at->lt(now()->subMinutes(2))) The direct download request did not start. Try again. @endif</small>
                                </span>
                                <span class="movie-import-actions">
                                    <form method="POST" action="{{ route('admin.library.movies.imports.start', $import) }}" data-import-start-form @if (! in_array($import->status, ['queued', 'failed'], true) && ! ($import->status === 'starting' && $import->updated_at->lt(now()->subMinutes(2)))) hidden @endif>
                                        @csrf
                                        <button class="text-button" type="submit">{{ $import->status === 'failed' ? 'Retry download' : 'Download now' }} →</button>
                                    </form>
                                    @if (in_array($import->status, ['queued', 'starting', 'running', 'failed'], true))
                                        <form method="POST" action="{{ route('admin.library.movies.imports.destroy', $import) }}" data-import-cancel-form onsubmit="return confirm('{{ $import->status === 'failed' ? 'Remove this failed import?' : 'Cancel and remove this import?' }}')">
                                            @csrf
                                            @method('DELETE')
                                            <button class="text-button movie-import-cancel" type="submit">{{ $import->status === 'failed' ? 'Remove failed import' : 'Cancel import' }}</button>
                                        </form>
                                    @endif
                                    <a class="text-button" data-import-movie-link href="{{ $import->movie_id ? route('admin.library.movies.show', $import->movie_id) : '#' }}" @if (! $import->movie_id) hidden @endif>View →</a>
                                </span>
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
