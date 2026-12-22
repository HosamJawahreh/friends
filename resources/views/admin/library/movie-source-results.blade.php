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
                    <p>Results for <span class="source-results-query">“{{ $query }}”</span>. Confirm the title and artwork before downloading.</p>
                </div>
                <a class="source-results-search-link" href="{{ route('admin.library.movies.create') }}">
                    Search another movie <span aria-hidden="true">↗</span>
                </a>
            </div>
        </section>

        @if ($error)
            <div class="library-studio-status source-results-error" role="alert" data-diagnostic-id="{{ $diagnosticId }}">
                <div>
                    <strong>Search temporarily unavailable</strong>
                    <p>{{ $error }}</p>
                    <small>Diagnostic reference: {{ $diagnosticId }}</small>
                </div>
            </div>
            <script>
                console.error('Movie source search failed', {
                    diagnosticId: {{ \Illuminate\Support\Js::from($diagnosticId) }},
                    message: {{ \Illuminate\Support\Js::from($error) }},
                    error: {{ \Illuminate\Support\Js::from($technicalError ?? $error) }},
                });
            </script>
        @endif

        @include('admin.library.partials.movie-imports')

        @if ($metadataNotice)
            <div class="source-results-notice" role="status"><p>{{ $metadataNotice }}</p></div>
        @endif

        <section class="admin-panel source-provider-panel" aria-label="Source status">
            <div class="source-provider-heading">
                <div>
                    <div class="eyebrow">SOURCE AVAILABILITY</div>
                    <h2>Search coverage</h2>
                </div>
                <span class="source-provider-count">{{ count($providerDisplayDiagnostics) }} {{ \Illuminate\Support\Str::plural('source', count($providerDisplayDiagnostics)) }} checked</span>
            </div>

            @if ($providerDisplayDiagnostics !== [])
                <ul class="source-provider-list">
                    @foreach ($providerDisplayDiagnostics as $provider)
                        <li class="source-provider-card source-provider-card--{{ strtolower($provider['status']) }}">
                            <span class="source-provider-indicator" aria-hidden="true"></span>
                            <span class="source-provider-copy">
                                <strong>{{ $provider['name'] }}</strong>
                                <small>{{ $provider['message'] }}</small>
                            </span>
                            <span class="source-provider-state">{{ $provider['label'] }}</span>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="source-provider-empty">No movie sources could be checked.</p>
            @endif
            @if ($canRetryTimedOutProviders)
                <div class="source-provider-retry">
                    <small>Retry timed-out sources once. Sources that denied access will be checked again on your next search.</small>
                    <a class="source-results-search-link" href="{{ route('admin.library.movies.source-search', ['title' => $query, 'retry_timeouts' => 1]) }}">
                        Retry timed-out sources <span aria-hidden="true">↻</span>
                    </a>
                </div>
            @endif
            @if ($canRetryBlockedProviders)
                <div class="source-provider-retry">
                    <small>Access denied providers are paused for 30 minutes. Retry now after updating the browser or source configuration.</small>
                    <a class="source-results-search-link" href="{{ route('admin.library.movies.source-search', ['title' => $query, 'retry_blocked' => 1]) }}">
                        Retry access denied sources <span aria-hidden="true">↻</span>
                    </a>
                </div>
            @endif
        </section>

        @if ($searchIncomplete && ($results !== [] || $localMovies->isNotEmpty()))
            <div class="source-results-notice" role="status">
                <strong>Some sources were unavailable</strong>
                <p>Some providers may be temporarily unavailable or may have denied access. Matches below include only sources that responded successfully.</p>
            </div>
        @endif

        @if ($results !== [] || $localMovies->isNotEmpty())
            <aside class="source-results-download-note" role="status">
                <span class="source-results-download-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none">
                        <path d="M12 3.75v10.5m0 0 4-4m-4 4-4-4M4.75 15.5v3.75h14.5V15.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
                    </svg>
                </span>
                <span class="source-results-download-copy">
                    <strong>Download directly to your library</strong>
                    <small>Your active downloads stay visible while you search for and start other movies.</small>
                </span>
                <a href="{{ route('admin.library.movies.create') }}">View progress <span aria-hidden="true">→</span></a>
            </aside>

            <section class="source-results-section" aria-label="Movie search results">
                <div class="source-results-toolbar">
                    <div>
                        <div class="eyebrow">MATCHES</div>
                        <h2>Movies to review <span class="source-results-count">{{ count($results) + $localMovies->count() }}</span></h2>
                    </div>
                    <p>Downloads are verified before they appear in your library.</p>
                </div>

                <div class="source-results-list">
                    @foreach ($localMovies as $movie)
                        <article class="source-result-card source-result-card--local">
                            <div class="source-result-art">
                                <img src="{{ $movie->search_poster ?: route('movies.poster', $movie) }}" alt="Poster for {{ $movie->search_display_title }}" loading="lazy" referrerpolicy="no-referrer">
                                <span class="source-result-art-label">IN LIBRARY</span>
                            </div>
                            <div class="source-result-copy">
                                <span class="source-result-source">YOUR LIBRARY</span>
                                <h3>{{ $movie->search_display_title }}</h3>
                                <p class="source-result-description">{{ $movie->search_description ?: ($movie->description ?: 'Already in your library.') }}</p>
                                @if ($movie->search_details_url)
                                    <a class="source-result-file" href="{{ $movie->search_details_url }}" target="_blank" rel="noopener noreferrer">Film details: Wikipedia</a>
                                @endif
                            </div>
                            <div class="source-result-actions">
                                <a class="source-result-view" href="{{ route('admin.library.movies.show', $movie) }}">
                                    View movie <span aria-hidden="true">→</span>
                                </a>
                                <a class="source-result-view" href="{{ route('admin.library.movies.edit', $movie) }}">
                                    Edit poster <span aria-hidden="true">→</span>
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
                                <span class="source-result-source">{{ $result['site'] === 'Wikipedia' ? 'FILM DETAILS' : $result['site'].' SOURCE' }}</span>
                                <h3>{{ $result['title'] }}</h3>
                                <p class="source-result-description">{{ $result['description'] ?: 'No short description was provided by this source.' }}</p>
                                @if (! empty($result['source_file']))
                                    <small class="source-result-file">
                                        Archive file: {{ $result['source_file'] }}
                                        @if (! empty($result['file_extension']))
                                            · {{ strtoupper($result['file_extension']) }}
                                        @endif
                                        @if (! empty($result['file_format']))
                                            · {{ $result['file_format'] }}
                                        @endif
                                        @if (! empty($result['file_size']))
                                            · {{ number_format($result['file_size'] / 1048576, 1) }} MB
                                        @endif
                                        @if (! empty($result['duration']))
                                            · {{ gmdate('H:i:s', (int) $result['duration']) }}
                                        @endif
                                    </small>
                                @endif
                                @if (! empty($result['metadata_warning']))
                                    <small class="source-result-duplicate-note">{{ $result['metadata_warning'] }}</small>
                                @endif
                                @if (! empty($result['details_url']))
                                    <a class="source-result-file" href="{{ $result['details_url'] }}" target="_blank" rel="noopener noreferrer">Film details: Wikipedia</a>
                                @endif
                                @if (($result['available'] ?? true) !== false && ($result['duplicate'] ?? false))
                                    <small class="source-result-duplicate-note">Already in the library or download queue.</small>
                                @endif
                            </div>
                            <div class="source-result-actions">
                                @if (($result['available'] ?? true) === false)
                                    <span class="source-result-duplicate">No verified download source</span>
                                @elseif ($result['duplicate'] ?? false)
                                    <span class="source-result-duplicate">Already added</span>
                                @elseif (! empty($result['token']))
                                    <form method="POST" action="{{ route('admin.library.movies.import') }}">
                                        @csrf
                                        <input type="hidden" name="candidate" value="{{ $result['token'] }}">
                                        <button class="source-import-button" type="submit">
                                            Download to library <span aria-hidden="true">↓</span>
                                        </button>
                                    </form>
                                @else
                                    <span class="source-result-duplicate">Download unavailable</span>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        @elseif (! $error)
            <section class="source-empty-state {{ $searchIncomplete ? 'source-empty-state--partial' : '' }}" aria-live="polite">
                <span class="source-empty-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none">
                        <circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="1.6" />
                        <path d="m16 16 4.2 4.2" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" />
                    </svg>
                </span>
                <div>
                    @if ($searchIncomplete)
                        <div class="eyebrow">SEARCH INCOMPLETE</div>
                        <h2>We could not check every source</h2>
                        <p>Some sources may have denied access, and available sources returned no matches. Try the search again or add the movie manually.</p>
                        <a href="{{ route('admin.library.movies.create') }}">Return to Movie Studio <span aria-hidden="true">→</span></a>
                    @else
                        <div class="eyebrow">NO MATCHES FOUND</div>
                        <h2>No matches for this title</h2>
                        <p>Try adding the release year or searching with an alternate title.</p>
                        <a href="{{ route('admin.library.movies.create') }}">Search another title <span aria-hidden="true">→</span></a>
                    @endif
                </div>
            </section>
        @endif
    </div>
@endsection
