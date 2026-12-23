@extends('layouts.app')

@section('title', $movie['title'].' · Movie details')

@section('content')
    <div class="page-shell upload-page library-studio-page source-results-page">
        <a class="back-link" href="{{ route('admin.library.movies.create') }}">← Movie studio</a>
        <section class="library-studio-heading">
            <div class="eyebrow">SELECTED MOVIE</div>
            <h1>{{ $movie['title'] }}</h1>
            <p>Metadata from {{ implode(' and ', $movie['metadata_providers'] ?? array_keys($movie['sources'])) }}.</p>
            @if (! empty($movie['selected_provider']))
                <p>Download preview resolved through {{ $movie['selected_provider'] }}. A fresh URL will be resolved when you import.</p>
            @endif
        </section>
        <section class="admin-panel source-provider-panel">
            @if (! empty($movie['poster']))
                <img src="{{ $movie['poster'] }}" alt="Poster for {{ $movie['title'] }}" loading="lazy" referrerpolicy="no-referrer">
            @endif
            <p>{{ $movie['description'] ?: 'No description was available.' }}</p>
            @if (! empty($movie['year']))<p>Release year: {{ $movie['year'] }}</p>@endif
            @if (! empty($movie['genres']))<p>Genres: {{ implode(', ', $movie['genres']) }}</p>@endif
            @if (! empty($movie['director']))<p>Director: {{ implode(', ', $movie['director']) }}</p>@endif
            @if (! empty($movie['writers']))<p>Writers: {{ implode(', ', $movie['writers']) }}</p>@endif
            @if (! empty($movie['cast']))<p>Cast: {{ implode(', ', $movie['cast']) }}</p>@endif
            @if (! empty($movie['imdb_rating']))<p>Displayed IMDb rating: {{ $movie['imdb_rating'] }}</p>@endif
            @foreach ($movie['sources'] as $source => $url)
                <p><a href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $source }} details</a></p>
            @endforeach
            @if (! empty($movie['download_variants']))
                @if (! empty($movie['resolution_errors']))
                    <p role="status">{{ implode(', ', $movie['resolution_errors']) }} could not resolve a valid download; the next provider was checked.</p>
                @endif
                <form method="POST" action="{{ route('admin.library.movies.import') }}">
                    @csrf
                    <input type="hidden" name="candidate" value="{{ $token }}">
                    <label for="movie-download-variant">Download server and actual quality</label>
                    <select id="movie-download-variant" name="variant" required>
                        @foreach ($movie['download_variants'] as $index => $variant)
                            <option value="{{ $index }}">{{ $variant['quality'] }} · {{ $variant['server'] ?? 'download server' }} · {{ $variant['label'] }}</option>
                        @endforeach
                    </select>
                    @if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
                    <button class="source-import-button" type="submit">Download and verify movie →</button>
                </form>
            @else
                <p role="status">None of the checked providers returned a validated media file. Metadata alone cannot be imported as playable media.</p>
            @endif
            <a href="{{ route('admin.library.movies.create') }}">Upload a video you own to your private library →</a>
        </section>
    </div>
@endsection
