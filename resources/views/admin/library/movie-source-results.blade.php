@extends('layouts.app')

@section('title', 'Movie Source Search')

@section('content')
    <div class="page-shell upload-page library-studio-page source-results-page">
        <a class="back-link" href="{{ route('admin.library.movies.create') }}">
            <span aria-hidden="true">←</span> Movie studio
        </a>

        <section class="library-studio-heading source-results-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> SOURCE SEARCH RESULTS</div>
            <div class="source-results-heading-row">
                <div>
                    <h1>Review <em>results.</em></h1>
                    <p>Results for <span class="source-results-query">“{{ $query }}”</span>. Check the title and artwork before importing.</p>
                </div>
                <a class="source-results-search-link" href="{{ route('admin.library.movies.create') }}">
                    Search another movie <span aria-hidden="true">↗</span>
                </a>
            </div>
        </section>

        @if ($error)
            <div class="library-studio-status source-results-error" role="alert" data-diagnostic-id="{{ $diagnosticId }}">
                <div>
                    <strong>Search could not finish</strong>
                    <p>{{ $error }}</p>
                    <small>Diagnostic reference: {{ $diagnosticId }}</small>
                </div>
            </div>
            <script>
                console.error('Movie source search failed', {
                    diagnosticId: {{ \Illuminate\Support\Js::from($diagnosticId) }},
                    error: {{ \Illuminate\Support\Js::from($error) }},
                });
            </script>
        @endif

        <section class="admin-panel source-provider-panel" aria-label="Source status">
            <div class="source-provider-heading">
                <div>
                    <div class="eyebrow">SEARCH HEALTH</div>
                    <h2>Source status</h2>
                </div>
                <span class="source-provider-count">{{ count($providerDiagnostics) }} {{ \Illuminate\Support\Str::plural('source', count($providerDiagnostics)) }} checked</span>
            </div>

            @if ($providerDiagnostics !== [])
                <ul class="source-provider-list">
                    @foreach ($providerDiagnostics as $provider)
                        <li class="source-provider-card source-provider-card--{{ strtolower($provider['status']) }}">
                            <span class="source-provider-indicator" aria-hidden="true"></span>
                            <span class="source-provider-copy">
                                <strong>{{ $provider['name'] }}</strong>
                                <small>{{ ! empty($provider['message']) ? $provider['message'] : str_replace('_', ' ', $provider['status']) }}</small>
                            </span>
                            <span class="source-provider-state">{{ str_replace('_', ' ', $provider['status']) }}</span>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="source-provider-empty">No movie sources are configured for this search.</p>
            @endif
        </section>

        @if ($results !== [] || $localMovies->isNotEmpty())
            <section class="source-results-section" aria-label="Movie search results">
                <div class="source-results-toolbar">
                    <div>
                        <div class="eyebrow">MATCHES</div>
                        <h2>Movies to review <span class="source-results-count">{{ count($results) + $localMovies->count() }}</span></h2>
                    </div>
                    <p>Check each poster before importing.</p>
                </div>

                <div class="source-results-list">
                    @foreach ($localMovies as $movie)
                        <article class="source-result-card source-result-card--local">
                            <div class="source-result-art">
                                <img src="{{ route('movies.poster', $movie) }}" alt="Poster for {{ $movie->title }}" loading="lazy">
                                <span class="source-result-art-label">IN LIBRARY</span>
                            </div>
                            <div class="source-result-copy">
                                <span class="source-result-source">YOUR LIBRARY</span>
                                <h3>{{ $movie->title }}</h3>
                                <p>Already in your library.</p>
                            </div>
                            <div class="source-result-actions">
                                <a class="source-result-view" href="{{ route('admin.library.movies.show', $movie) }}">
                                    View movie <span aria-hidden="true">→</span>
                                </a>
                            </div>
                        </article>
                    @endforeach

                    @foreach ($results as $result)
                        <article class="source-result-card">
                            <div class="source-result-art">
                                @if (! empty($result['poster']))
                                    <img src="{{ $result['poster'] }}" alt="Poster for {{ $result['title'] }}" loading="lazy" referrerpolicy="no-referrer">
                                @else
                                    <span class="source-result-no-poster">
                                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                            <rect x="3.5" y="4.5" width="17" height="15" rx="1.5" stroke="currentColor" />
                                            <path d="m5 17 4.5-4.5 3 3 2-2 4.5 4.5M8 9h.01" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" />
                                        </svg>
                                        Poster unavailable
                                    </span>
                                @endif
                                <span class="source-result-art-label">{{ $result['site'] }}</span>
                            </div>
                            <div class="source-result-copy">
                                <span class="source-result-source">{{ $result['site'] }} SOURCE</span>
                                <h3>{{ $result['title'] }}</h3>
                                <p>{{ $result['duplicate'] ? 'Already in the library or import queue.' : 'Review the poster and title before adding this movie.' }}</p>
                            </div>
                            <div class="source-result-actions">
                                @if ($result['duplicate'])
                                    <span class="source-result-duplicate">Already added</span>
                                @else
                                    <form method="POST" action="{{ route('admin.library.movies.import') }}">
                                        @csrf
                                        <input type="hidden" name="candidate" value="{{ $result['token'] }}">
                                        <button class="source-import-button" type="submit">
                                            Import this movie <span aria-hidden="true">→</span>
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        @elseif (! $error)
            <section class="source-empty-state" aria-live="polite">
                <span class="source-empty-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none">
                        <circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="1.6" />
                        <path d="m16 16 4.2 4.2" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" />
                    </svg>
                </span>
                <div>
                    <div class="eyebrow">NO MATCHES FOUND</div>
                    <h2>Try a different search</h2>
                    <p>Adding the release year can help narrow down the right movie.</p>
                    <a href="{{ route('admin.library.movies.create') }}">Search another title <span aria-hidden="true">→</span></a>
                </div>
            </section>
        @endif
    </div>
@endsection
