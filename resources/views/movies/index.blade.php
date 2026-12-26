@extends('layouts.app')

@section('title', 'Friends Library')

@section('content')
    <div class="page-shell movies-page">
        @if (session('status'))
            <div class="library-studio-status" data-home-import-status role="status">{{ session('status') }}</div>
        @endif
        <section class="home-cover" aria-label="Friends TV featured cover">
            <img class="home-cover-image" src="{{ asset('images/hero/friends-central-perk-cover.jpeg') }}" alt="" width="1620" height="645" loading="eager" fetchpriority="high" decoding="async">
            <div class="home-cover-content">
                @if ($continueWatching !== null)
                    <section class="home-continue-strip" aria-labelledby="continue-watching-heading">
                        <div class="home-continue-copy">
                            <div class="eyebrow" id="continue-watching-heading">Continue Watching</div>
                            <strong>{{ $continueWatching['title'] }}</strong>
                            <span>{{ $continueWatching['subtitle'] }}</span>
                        </div>
                        <a class="home-continue-art" href="{{ $continueWatching['url'] }}" aria-label="Continue {{ $continueWatching['title'] }}">
                            <img src="{{ $continueWatching['poster_url'] }}" alt="" loading="eager">
                            @if ($continueWatching['percent'] > 0)
                                <span class="home-continue-progress"><span style="width: {{ $continueWatching['percent'] }}%"></span></span>
                            @endif
                        </a>
                        <a class="home-continue-action" href="{{ $continueWatching['url'] }}">Continue Watching <span aria-hidden="true">→</span></a>
                    </section>
                @else
                    <div class="home-cover-welcome">
                        <div class="eyebrow">YOUR PRIVATE LIBRARY</div>
                        <h1>Good stories. Together.</h1>
                        <p>Pick a favorite and make it a Friends night.</p>
                        <a class="button button-primary" href="#movie-library-heading">Browse Friends Library <span aria-hidden="true">↓</span></a>
                    </div>
                @endif
                <ul class="home-feature-strip" aria-label="{{ __('Friends TV features') }}">
                    <li class="home-feature">
                        <span class="home-feature-icon" aria-hidden="true"><span class="home-feature-language-icon">CC</span></span>
                        <span class="home-feature-copy">
                            <strong>{{ __('MultiLang Subtitle') }}</strong>
                            <span>{{ __('Watch or download with your preferred subtitles.') }}</span>
                        </span>
                    </li>
                    <li class="home-feature">
                        <span class="home-feature-icon" aria-hidden="true">
                            <svg viewBox="0 0 32 32"><circle cx="13" cy="13" r="8"></circle><path d="m19 19 8 8"></path></svg>
                        </span>
                        <span class="home-feature-copy">
                            <strong>{{ __('Search & Download') }}</strong>
                            <span>{{ __('Can\'t find it? Search and download any movie or series.') }}</span>
                        </span>
                    </li>
                    <li class="home-feature">
                        <span class="home-feature-icon" aria-hidden="true">
                            <svg viewBox="0 0 32 32"><circle cx="16" cy="16" r="12"></circle><path d="m14 11 8 5-8 5z"></path></svg>
                        </span>
                        <span class="home-feature-copy">
                            <strong>{{ __('Resume Anytime') }}</strong>
                            <span>{{ __('Continue from where you left off.') }}</span>
                        </span>
                    </li>
                </ul>
            </div>
        </section>
        <section class="content-section movie-library" aria-labelledby="movie-library-heading">
            <div class="section-heading library-heading">
                <h2 class="sr-only" id="movie-library-heading">{{ $type === 'all' ? __('Friends Library') : ($type === 'movies' ? __('Movies') : __('Series')) }}</h2>
                <form class="search-form home-library-search" method="GET" action="{{ route('home') }}" role="search"
                      data-live-search data-current-query="{{ $search }}">
                    <input type="hidden" name="type" value="{{ $type }}">
                    <label class="sr-only" for="movie-search">{{ __('Search your library') }}</label>
                    <span class="home-library-search-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none">
                            <circle cx="10.8" cy="10.8" r="6.8" />
                            <path d="m16 16 4.2 4.2" />
                        </svg>
                    </span>
                    <input id="movie-search" name="q" value="{{ $search }}" maxlength="100" placeholder="{{ __('Search movies and series...') }}" autocomplete="off">
                    @if ($search !== '')
                        <a class="clear-search" href="{{ route('home', ['type' => $type]) }}" aria-label="Clear search">
                            <svg viewBox="0 0 20 20" aria-hidden="true"><path d="m5 5 10 10M15 5 5 15" /></svg>
                        </a>
                    @endif
                    <button class="home-search-submit" type="submit">
                        <span>{{ __('Search') }}</span>
                        <svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M3.5 10h12m-5-5 5 5-5 5" /></svg>
                    </button>
                </form>
            </div>
            <p id="library-search-feedback" class="library-search-feedback home-library-search-feedback sr-only" data-search-feedback role="status" aria-live="polite"></p>

            <section class="admin-panel library-managed-panel home-download-progress" data-home-download-progress
                     data-movie-status-url="@can('add-movies'){{ route('admin.library.movies.imports.status') }}@endcan"
                     data-series-status-url="@can('add-series'){{ route('admin.library.series.imports.status') }}@endcan"
                     aria-labelledby="home-download-progress-title" hidden>
                <div class="library-managed-toolbar">
                    <div>
                        <div class="eyebrow">FRIENDS LIBRARY</div>
                        <h2 id="home-download-progress-title">Download progress</h2>
                    </div>
                    <button class="text-button" type="button" data-home-download-refresh>Refresh <span aria-hidden="true">↻</span></button>
                </div>
                <p class="home-download-error" data-home-download-error role="status" hidden></p>
                <p class="home-download-empty" data-home-download-empty>Your download is being prepared.</p>
                <ul class="home-download-list" data-home-download-list></ul>
            </section>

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
                        <div class="eyebrow">{{ $search !== '' ? __('WE COULDN\'T FIND IT') : __('READY WHEN YOU ARE') }}</div>
                        <h3>{{ $search !== '' ? __('No matches in Friends Library') : ($type === 'movies' ? __('Your movie night starts here.') : __('No series have been added yet.')) }}</h3>
                        <p>
                            {{ $search !== ''
                                ? "Don't worry. You can download it to Friends Library and enjoy it together."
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
                @if ($search !== '')
                    <div class="home-library-import-actions {{ $items->isEmpty() ? 'home-library-import-actions--empty' : 'home-library-import-actions--results' }}">
                        @if ($items->isNotEmpty())
                            <div class="home-library-import-copy">
                                <span class="home-library-import-eyebrow">Looking for a different title?</span>
                                <span class="home-library-import-hint">Search for it and add it to Friends Library.</span>
                            </div>
                        @endif
                        <div class="home-library-import-buttons">
                            @can('add-movies')
                                @if ($type !== 'series' && mb_strlen($search) >= 3)
                                    <button class="button button-primary" type="button"
                                            data-home-source-search="movie"
                                            data-search-url="{{ route('admin.library.movies.source-search') }}"
                                            data-search-query="{{ $search }}">Download this movie <span aria-hidden="true">↓</span></button>
                                @elseif ($type !== 'series')
                                    <span class="home-library-import-hint">Movie searches need at least 3 characters.</span>
                                @endif
                            @endcan
                            @can('add-series')
                                @if ($type !== 'movies' && mb_strlen($search) >= 2)
                                    <button class="button button-secondary" type="button"
                                            data-home-source-search="series"
                                            data-search-url="{{ route('admin.library.series.import.search') }}"
                                            data-search-query="{{ $search }}">Download this series <span aria-hidden="true">↓</span></button>
                                @elseif ($type !== 'movies')
                                    <span class="home-library-import-hint">Series searches need at least 2 characters.</span>
                                @endif
                            @endcan
                        </div>
                    </div>
                @endif
            </div>
            <div class="home-source-search-area">
                <div class="movie-search-loading" data-home-source-search-loading role="status" aria-live="polite" aria-atomic="true" hidden>
                    <span class="video-loading-dots" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span>
                    <span class="movie-search-loading-copy">
                        <strong data-home-source-search-title>Searching movie sources</strong>
                        <small data-home-source-search-detail>Checking available matches.</small>
                    </span>
                </div>
                <p class="home-source-search-feedback" data-home-source-search-feedback role="alert" hidden></p>
                <div class="source-search-inline-results" data-source-search-results aria-live="polite"></div>
                <div class="source-search-inline-results" data-home-series-results aria-live="polite"></div>
            </div>
        </section>
    </div>
@endsection
