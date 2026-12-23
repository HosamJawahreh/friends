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
                    <p>Results for <span class="source-results-query">“{{ $query }}”</span>. Select a movie and review its metadata and available qualities.</p>
                </div>
                <a class="source-results-search-link" href="{{ route('admin.library.movies.create') }}">
                    Search another movie <span aria-hidden="true">↗</span>
                </a>
            </div>
        </section>

        @if (session('status'))
            <div class="library-studio-status source-import-flash" role="status">
                <strong>Download queued</strong>
                <span>{{ session('status') }}</span>
            </div>
        @endif
        @if ($errors->any())
            <div class="library-studio-status source-results-error" role="alert">{{ $errors->first() }}</div>
        @endif

        @if ($error)
            <div class="library-studio-status source-results-error" role="alert" data-diagnostic-id="{{ $diagnosticId }}">
                <div>
                    <strong>Search temporarily unavailable</strong>
                    <p>{{ $error }}</p>
                    <small>Diagnostic reference: {{ $diagnosticId }}</small>
                    @if ($technicalError)
                        <details class="source-results-error-details" open>
                            <summary>Provider error details</summary>
                            <code>{{ \Illuminate\Support\Str::limit(strip_tags($technicalError), 1000) }}</code>
                        </details>
                    @endif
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

        @if ($metadataNotice)
            <div class="source-results-notice" role="status"><p>{{ $metadataNotice }}</p></div>
        @endif

        <section class="admin-panel source-provider-panel" aria-label="Source status">
            <div class="source-provider-heading">
                <div>
                    <div class="eyebrow">SOURCE AVAILABILITY</div>
                    <h2>Search coverage</h2>
                </div>
                <span class="source-provider-count">{{ count($providerDisplayDiagnostics) }} source{{ count($providerDisplayDiagnostics) === 1 ? '' : 's' }} checked</span>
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
                <p class="source-provider-empty">No provider returned a result.</p>
            @endif
        </section>

        @if ($searchIncomplete && ($results !== [] || $localMovies->isNotEmpty()))
            <div class="source-results-notice" role="status">
                <strong>The selected provider could not complete this search</strong>
                <p>You can retry the search now.</p>
            </div>
        @endif

        @if ($results !== [] || $localMovies->isNotEmpty())
            <section class="source-results-section" aria-label="Movie search results">
                <div class="source-results-toolbar">
                    <div>
                        <div class="eyebrow">MATCHES</div>
                        <h2>Movies to review <span class="source-results-count">{{ count($results) + $localMovies->count() }}</span></h2>
                    </div>
                    <p>Choose a quality to download. The file is verified before it appears in your library.</p>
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
                                    <a class="source-result-file" href="{{ $movie->search_details_url }}" target="_blank" rel="noopener noreferrer">Film details</a>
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
                                @if (! empty($result['poster_url']))
                                    <img src="{{ $result['poster_url'] }}" alt="Poster for {{ $result['title'] }}" loading="lazy" referrerpolicy="no-referrer">
                                @else
                                    <span class="source-result-no-poster">
                                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                            <rect x="3.5" y="4.5" width="17" height="15" rx="1.5" stroke="currentColor" />
                                            <path d="m5 17 4.5-4.5 3 3 2-2 4.5 4.5M8 9h.01" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" />
                                        </svg>
                                        Poster unavailable
                                    </span>
                                @endif
                                <span class="source-result-art-label">{{ strtoupper($result['provider'] ?? 'MOVIE SOURCE') }}</span>
                            </div>
                            <div class="source-result-copy">
                                <span class="source-result-source">Metadata from {{ implode(' + ', $result['metadata_sources'] ?? [$result['provider'] ?? 'movie source']) }}</span>
                                <h3>{{ $result['title'] }}</h3>
                                <p class="source-result-description">{{ $result['description'] ?: 'QFilm did not provide an editorial synopsis for this movie.' }}</p>
                                @if (! empty($result['year']))<small class="source-result-file">Release year: {{ $result['year'] }}</small>@endif
                                @if (! empty($result['genres']))<small class="source-result-file">Genres: {{ implode(', ', $result['genres']) }}</small>@endif
                                @if (! empty($result['director']))<small class="source-result-file">Director: {{ implode(', ', $result['director']) }}</small>@endif
                                @if (! empty($result['writers']))<small class="source-result-file">Writers: {{ implode(', ', $result['writers']) }}</small>@endif
                                @if (! empty($result['cast']))<small class="source-result-file">Cast: {{ implode(', ', $result['cast']) }}</small>@endif
                                @if (! empty($result['imdb_rating']))<small class="source-result-file">Displayed IMDb rating: {{ $result['imdb_rating'] }}</small>@endif
                                @if (! empty($result['subtitle_languages']))<small class="source-result-file">Subtitles: {{ implode(', ', $result['subtitle_languages']) }}</small>@endif
                                @if (! empty($result['quality_options']))
                                    <small class="source-result-file">Available qualities: {{ implode(', ', array_map(fn (array $quality): string => trim($quality['quality'].' '.($quality['displayed_size'] ?? '')), $result['quality_options'])) }}</small>
                                @endif
                            </div>
                            <div class="source-result-actions">
                                @if ($result['quality_options'] !== [])
                                    <form method="POST" action="{{ route('admin.library.movies.import') }}" class="source-result-download-form" data-movie-import-form>
                                        @csrf
                                        <input type="hidden" name="candidate" value="{{ $result['token'] }}">
                                        <label for="source-quality-{{ $loop->index }}">Download quality</label>
                                        <div class="source-result-download-controls">
                                            <select id="source-quality-{{ $loop->index }}" name="variant" required aria-label="Download quality for {{ $result['title'] }}">
                                                @foreach ($result['quality_options'] as $index => $quality)
                                                    <option value="{{ $index }}">{{ $quality['quality'] }}{{ ! empty($quality['displayed_size']) ? ' · '.$quality['displayed_size'] : '' }}</option>
                                                @endforeach
                                            </select>
                                            <button class="source-import-button" type="submit">Download movie <span aria-hidden="true">↓</span></button>
                                        </div>
                                        <small>Quality is checked again before the download starts.</small>
                                    </form>
                                    <form method="POST" action="{{ route('admin.library.movies.source-select') }}" class="source-result-details-form">
                                        @csrf
                                        <input type="hidden" name="candidate" value="{{ $result['token'] }}">
                                        <button class="source-result-details-button" type="submit">Review details <span aria-hidden="true">↗</span></button>
                                    </form>
                                @else
                                    <span class="source-result-unavailable">No downloadable qualities are available</span>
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
                        <h2>Movie source search is unavailable</h2>
                        <p>The selected provider could not complete this request. Try the search again or add the movie manually.</p>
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

        @include('admin.library.partials.movie-imports')
    </div>
@endsection
