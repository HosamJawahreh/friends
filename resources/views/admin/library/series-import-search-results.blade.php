@extends('layouts.app')

@section('title', 'Series search results · '.$query)

@section('content')
    <div class="page-shell upload-page library-studio-page source-results-page">
        <a class="back-link" href="{{ route('admin.library.series.create') }}">
            <span aria-hidden="true">←</span> Series Studio
        </a>

        <section class="library-studio-heading source-results-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> FILMOHUB SERIES SEARCH</div>
            <div class="source-results-heading-row">
                <div>
                    <h1>Review <em>results.</em></h1>
                    <p>Series matching <span class="source-results-query">“{{ $query }}”</span>. Select a result to inspect every available season and episode.</p>
                </div>
                <a class="source-results-search-link" href="{{ route('admin.library.series.create') }}">
                    Search another series <span aria-hidden="true">↗</span>
                </a>
            </div>
        </section>

        @if ($errors->any())
            <div class="library-studio-status source-results-error" role="alert">{{ $errors->first() }}</div>
        @endif

        @if ($results !== [])
            <section class="source-results-section" aria-label="Series search results">
                <div class="source-results-toolbar">
                    <div>
                        <div class="eyebrow">MATCHES</div>
                        <h2>Series to review <span class="source-results-count">{{ count($results) }}</span></h2>
                    </div>
                    <p>Episode imports keep the selected title and queue all available seasons.</p>
                </div>

                <div class="source-results-list">
                    @foreach ($results as $result)
                        <article class="source-result-card">
                            <div class="source-result-art">
                                @if ($result['poster_url'])
                                    <img src="{{ $result['poster_url'] }}" alt="Poster for {{ $result['title'] }}" loading="lazy" referrerpolicy="no-referrer">
                                @else
                                    <span class="source-result-no-poster">Poster unavailable</span>
                                @endif
                                <span class="source-result-art-label">SERIES</span>
                            </div>
                            <div class="source-result-copy">
                                <h3>{{ $result['title'] }}</h3>
                                <p class="source-result-description">{{ $result['description'] ?: 'No synopsis was provided for this series.' }}</p>
                                @if ($result['year'])
                                    <small class="source-result-file">Release year: {{ $result['year'] }}</small>
                                @endif
                                @if ($result['genres'] !== [])
                                    <small class="source-result-file">Genres: {{ implode(', ', $result['genres']) }}</small>
                                @endif
                                @if ($result['original_language'])
                                    <small class="source-result-file">Original language: {{ strtoupper($result['original_language']) }}</small>
                                @endif
                            </div>
                            <div class="source-result-actions">
                                <form method="POST" action="{{ route('admin.library.series.import.preview') }}">
                                    @csrf
                                    <input type="hidden" name="candidate" value="{{ $result['candidate_token'] }}">
                                    <button class="source-result-view" type="submit">
                                        Preview all episodes <span aria-hidden="true">→</span>
                                    </button>
                                </form>
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        @else
            <div class="library-studio-empty">No Filmohub series matched this search. Try the original title or a shorter query.</div>
        @endif
    </div>
@endsection
