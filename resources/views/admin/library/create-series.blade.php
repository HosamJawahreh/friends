@extends('layouts.app')

@section('title', 'Create a Series')

@section('content')
    @php
        $canManageSeries = auth()->user()->can('manage-users');
        $activeSeriesStudioTab = request()->query('tab', 'find');
        $activeSeriesStudioTab = $canManageSeries && in_array($activeSeriesStudioTab, ['find', 'create', 'collection'], true)
            ? $activeSeriesStudioTab
            : 'find';
    @endphp

    <div class="page-shell upload-page library-studio-page @if ($canManageSeries) admin-dashboard-shell @endif">
        @if ($canManageSeries)
            @include('admin.partials.sidebar')
        @endif
        <div class="admin-dashboard-content">
        @if ($canManageSeries)
            <a class="back-link" href="{{ route('admin.library.index') }}"><span aria-hidden="true">←</span> Library Studio</a>
        @else
            <a class="back-link" href="{{ route('home') }}"><span aria-hidden="true">←</span> Library</a>
        @endif

        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE LIBRARY · SERIES STUDIO</div>
            <h1>Series</h1>
            <p>
                @if ($canManageSeries)
                    Find a series to import, create a series and add episodes, or manage the series already in your library.
                @else
                    Search for a series to add to your library and follow its import progress.
                @endif
            </p>
        </section>

        @if (session('status'))
            <div class="library-studio-status" role="status">{{ session('status') }}</div>
        @endif
        @if (session('error'))
            <div class="library-studio-status" role="alert">{{ session('error') }}</div>
        @endif

        <div class="library-studio-column library-studio-single-column">
            <div class="studio-tabs" data-studio-tabs>
                <div class="studio-tab-list" role="tablist" aria-label="Series studio sections">
                    <button class="studio-tab" id="series-studio-tab-find" type="button" role="tab"
                            aria-controls="series-studio-panel-find" aria-selected="{{ $activeSeriesStudioTab === 'find' ? 'true' : 'false' }}"
                            tabindex="{{ $activeSeriesStudioTab === 'find' ? '0' : '-1' }}" data-studio-tab="find">
                        Find a series
                    </button>
                    @if ($canManageSeries)
                        <button class="studio-tab" id="series-studio-tab-create" type="button" role="tab"
                                aria-controls="series-studio-panel-create" aria-selected="{{ $activeSeriesStudioTab === 'create' ? 'true' : 'false' }}"
                                tabindex="{{ $activeSeriesStudioTab === 'create' ? '0' : '-1' }}" data-studio-tab="create">
                            Create a series
                        </button>
                        <button class="studio-tab" id="series-studio-tab-collection" type="button" role="tab"
                                aria-controls="series-studio-panel-collection" aria-selected="{{ $activeSeriesStudioTab === 'collection' ? 'true' : 'false' }}"
                                tabindex="{{ $activeSeriesStudioTab === 'collection' ? '0' : '-1' }}" data-studio-tab="collection">
                            Series
                        </button>
                    @endif
                </div>

                <section class="studio-panel" id="series-studio-panel-find" role="tabpanel"
                         aria-labelledby="series-studio-tab-find" tabindex="0" data-studio-panel="find"
                         @if ($activeSeriesStudioTab !== 'find') hidden @endif>
                    <section class="admin-panel series-create-panel">
                        <div class="upload-panel-heading">
                            <div>
                                <div class="eyebrow">IMPORT A COMPLETE SERIES</div>
                                <h2>Series search and import</h2>
                                <p class="admin-panel-copy">Search by title, review a match, then queue all available non-dubbed 720p episodes across every season. Existing episodes are kept.</p>
                            </div>
                        </div>
                        <form class="series-create-form" method="GET" action="{{ route('admin.library.series.import.search') }}"
                              data-series-source-search data-auto-search="{{ $importQuery !== '' ? 'true' : 'false' }}">
                            <label class="movie-upload-field">
                                Search series
                                <input name="query" type="search" value="{{ $importQuery ?: old('query') }}" maxlength="100" minlength="2" required autocomplete="off" placeholder="e.g. Sherlock">
                                @error('query') <span class="form-error">{{ $message }}</span> @enderror
                            </label>
                            <button class="button button-primary" type="submit" data-series-source-submit>
                                <span data-series-source-submit-label>Search series</span>
                                <span aria-hidden="true">⌕</span>
                            </button>
                            <div class="movie-search-loading" data-series-source-loading role="status" aria-live="polite" aria-atomic="true" hidden>
                                <span class="video-loading-dots" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span>
                                <span class="movie-search-loading-copy">
                                    <strong>Searching series</strong>
                                    <small>Checking available seasons and episodes.</small>
                                </span>
                            </div>
                        </form>
                    </section>

                    @include('admin.library.partials.series-imports', ['seriesImports' => $seriesImports])
                </section>

                @if ($canManageSeries)
                <section class="studio-panel" id="series-studio-panel-create" role="tabpanel"
                         aria-labelledby="series-studio-tab-create" tabindex="0" data-studio-panel="create"
                         @if ($activeSeriesStudioTab !== 'create') hidden @endif>
                    <section class="admin-panel series-create-panel">
                        <div class="upload-panel-heading">
                            <div>
                                <div class="eyebrow">STEP 1 · SERIES DETAILS</div>
                                <h2>Create a series entry</h2>
                                <p class="admin-panel-copy">Required: title and number of seasons. Description and poster are optional. For a ten-season show, enter 10; you can add episodes after saving.</p>
                            </div>
                        </div>
                        <form class="series-create-form" method="POST" action="{{ route('admin.library.series.store', ['tab' => 'create']) }}" enctype="multipart/form-data">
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
                </section>
                @endif

                @if ($canManageSeries)
                <section class="studio-panel" id="series-studio-panel-collection" role="tabpanel"
                         aria-labelledby="series-studio-tab-collection" tabindex="0" data-studio-panel="collection"
                         @if ($activeSeriesStudioTab !== 'collection') hidden @endif>
                    <section class="admin-panel library-managed-panel">
                        <div class="library-managed-toolbar">
                            <div class="section-heading">
                                <div>
                                    <div class="eyebrow">SERIES ALREADY IN YOUR LIBRARY</div>
                                    <h2>Series <span class="admin-count" data-library-count>{{ $series->total() }}</span></h2>
                                </div>
                            </div>
                            <form class="search-form library-managed-search" method="GET" action="{{ route('admin.library.series.create', ['tab' => 'collection']) }}"
                                  role="search" data-live-search data-current-query="{{ $search }}">
                                <label class="sr-only" for="managed-series-search">Search managed series</label>
                                <span aria-hidden="true">⌕</span>
                                <input id="managed-series-search" name="q" value="{{ $search }}" maxlength="100" placeholder="Search series..." autocomplete="off">
                                @if ($search !== '')
                                    <a class="clear-search" href="{{ route('admin.library.series.create', ['tab' => 'collection']) }}" aria-label="Clear series search">×</a>
                                @endif
                                <input type="hidden" name="tab" value="collection">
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
                                            <span class="library-managed-actions">
                                                <span class="library-managed-kind">SERIES</span>
                                                <a class="text-button" href="{{ route('admin.library.series.edit', $item) }}">Edit <span aria-hidden="true">↗</span></a>
                                                @unless ($item->slug === 'friends')
                                                    <form method="POST" action="{{ route('admin.library.series.destroy', $item) }}" onsubmit="return confirm('Delete this series and all its episodes? Private media files will be kept.')">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button class="text-button" type="submit">Delete <span aria-hidden="true">×</span></button>
                                                    </form>
                                                @endunless
                                            </span>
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
                                    {{ $search !== '' ? 'No series match your search.' : 'Create your first series to start building your library.' }}
                                </p>
                            @endif
                        </div>
                    </section>
                    @endif
                </section>
            </div>
        </div>
        </div>
    </div>
@endsection
