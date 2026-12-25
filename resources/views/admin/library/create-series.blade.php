@extends('layouts.app')

@section('title', 'Create a Series')

@section('content')
    <div class="page-shell upload-page library-studio-page">
        <a class="back-link" href="{{ route('admin.library.index') }}"><span aria-hidden="true">←</span> Library Studio</a>

        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE LIBRARY · SERIES STUDIO</div>
            <h1>Build a <em>series.</em></h1>
            <p>Start with the series details and season count. Then choose a series and assign each MP4 to its season and episode number.</p>
        </section>

        @if (session('status'))
            <div class="library-studio-status" role="status">{{ session('status') }}</div>
        @endif
        @if (session('error'))
            <div class="library-studio-status" role="alert">{{ session('error') }}</div>
        @endif

        <div class="library-studio-column library-studio-single-column">
            <section class="admin-panel series-create-panel">
                <div class="upload-panel-heading">
                    <div>
                        <div class="eyebrow">IMPORT A COMPLETE SERIES</div>
                        <h2>Filmohub series import</h2>
                        <p class="admin-panel-copy">Search Filmohub by title, review the matching series, then queue all available non-dubbed 720p episodes across every season. Existing episodes are kept.</p>
                    </div>
                </div>
                <form class="series-create-form" method="GET" action="{{ route('admin.library.series.import.search') }}">
                    <label class="movie-upload-field">
                        Search series
                        <input name="query" type="search" value="{{ old('query') }}" maxlength="100" minlength="2" required autocomplete="off" placeholder="e.g. Sherlock">
                        @error('query') <span class="form-error">{{ $message }}</span> @enderror
                    </label>
                    <button class="button button-primary" type="submit">Search Filmohub <span aria-hidden="true">⌕</span></button>
                </form>
            </section>

            @include('admin.library.partials.series-imports', ['seriesImports' => $seriesImports])

            <section class="admin-panel series-create-panel">
                <div class="upload-panel-heading">
                    <div>
                        <div class="eyebrow">STEP 1 · SERIES DETAILS</div>
                        <h2>Create a series entry</h2>
                        <p class="admin-panel-copy">Required: title and number of seasons. Description and poster are optional. For a ten-season show, enter 10; you can add episodes after saving.</p>
                    </div>
                </div>
                <form class="series-create-form" method="POST" action="{{ route('admin.library.series.store') }}" enctype="multipart/form-data">
                    @csrf
                    <label class="movie-upload-field">
                        Series title <span class="required-label">REQUIRED</span>
                        <input name="title" value="{{ old('title') }}" maxlength="255" required autocomplete="off" placeholder="e.g. The Example Show">
                        @error('title') <span class="form-error">{{ $message }}</span> @enderror
                    </label>
                    <label class="movie-upload-field">
                        Number of seasons <span class="required-label">REQUIRED</span>
                        <input name="season_count" type="number" value="{{ old('season_count', 1) }}" min="1" max="99" required>
                        <span class="optional-help">Enter a number from 1 to 99. Episode uploads will use this to limit season choices.</span>
                        @error('season_count') <span class="form-error">{{ $message }}</span> @enderror
                    </label>
                    <label class="movie-upload-field">
                        Description <span class="optional-label">OPTIONAL</span>
                        <textarea name="description" maxlength="2000" rows="3" placeholder="A short introduction for your family">{{ old('description') }}</textarea>
                        @error('description') <span class="form-error">{{ $message }}</span> @enderror
                    </label>
                    <label class="movie-upload-field">
                        Series poster <span class="optional-label">OPTIONAL · JPG, PNG, WEBP · 10 MB MAX</span>
                        <input type="file" name="poster" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                        @error('poster') <span class="form-error">{{ $message }}</span> @enderror
                    </label>
                    <button class="button button-primary" type="submit">Save series details <span aria-hidden="true">＋</span></button>
                </form>
            </section>

            @include('admin.episodes.partials.upload-form', [
                'kind' => 'series-episodes',
                'series' => $seriesOptions,
                'selectedSeriesId' => $selectedSeriesId,
            ])

            <section class="admin-panel library-managed-panel">
                <div class="library-managed-toolbar">
                    <div class="section-heading">
                        <div>
                            <div class="eyebrow">SERIES ALREADY IN YOUR LIBRARY</div>
                            <h2>Series <span class="admin-count" data-library-count>{{ $series->total() }}</span></h2>
                        </div>
                    </div>
                    <form class="search-form library-managed-search" method="GET" action="{{ route('admin.library.series.create') }}"
                          role="search" data-live-search data-current-query="{{ $search }}">
                        <label class="sr-only" for="managed-series-search">Search managed series</label>
                        <span aria-hidden="true">⌕</span>
                        <input id="managed-series-search" name="q" value="{{ $search }}" maxlength="100" placeholder="Search series..." autocomplete="off">
                        @if ($search !== '')
                            <a class="clear-search" href="{{ route('admin.library.series.create') }}" aria-label="Clear series search">×</a>
                        @endif
                    </form>
                </div>
                <p class="library-search-feedback sr-only" data-search-feedback role="status" aria-live="polite"></p>

                <div data-library-results>
                    @if ($series->isNotEmpty())
                        <ul class="library-managed-list">
                            @foreach ($series as $item)
                                <li class="library-managed-row">
                                    <span class="library-managed-art"><img src="{{ route('series.poster', $item) }}" alt="" loading="lazy"></span>
                                    <span class="library-managed-copy">
                                        <strong>{{ $item->title }}</strong>
                                        <small>{{ $item->season_count }} {{ $item->season_count === 1 ? 'season' : 'seasons' }} · {{ $item->available_episodes_count }} {{ $item->available_episodes_count === 1 ? 'episode' : 'episodes' }} available</small>
                                    </span>
                                    <span class="library-managed-kind">SERIES</span>
                                </li>
                            @endforeach
                        </ul>
                        @if ($series->hasPages())
                            <nav class="library-pagination" aria-label="Series pagination">
                                <span class="library-pagination-summary">
                                    Showing {{ $series->firstItem() }}&ndash;{{ $series->lastItem() }} of {{ $series->total() }} series
                                </span>
                                <div class="library-pagination-controls">
                                    @if ($series->previousPageUrl())
                                        <a href="{{ $series->previousPageUrl() }}" rel="prev">Previous</a>
                                    @else
                                        <span aria-disabled="true">Previous</span>
                                    @endif
                                    <span class="library-pagination-current" aria-current="page">Page {{ $series->currentPage() }}</span>
                                    @if ($series->nextPageUrl())
                                        <a href="{{ $series->nextPageUrl() }}" rel="next">Next</a>
                                    @else
                                        <span aria-disabled="true">Next</span>
                                    @endif
                                </div>
                            </nav>
                        @endif
                    @else
                        <p class="library-studio-empty">
                            {{ $search !== '' ? 'No series match your search.' : 'Create your first series above. Its episode uploader will be ready on this page.' }}
                        </p>
                    @endif
                </div>
            </section>
        </div>
    </div>
@endsection
