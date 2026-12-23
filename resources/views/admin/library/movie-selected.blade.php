@extends('layouts.app')

@section('title', $movie['title'].' · Movie details')

@section('content')
    <div class="page-shell upload-page library-studio-page source-results-page">
        <a class="back-link" href="{{ route('admin.library.movies.create') }}">← Movie studio</a>
        <section class="library-studio-heading">
            <div class="eyebrow">{{ strtoupper($movie['provider'] ?? 'MOVIE') }} MOVIE DETAILS</div>
            <h1>{{ $movie['title'] }}</h1>
            <p>Metadata and download options from {{ $movie['provider'] ?? 'the provider' }}. A fresh media URL will be resolved after you choose a quality.</p>
        </section>
        <section class="admin-panel source-provider-panel">
            @if (! empty($movie['poster_url']))
                <img src="{{ $movie['poster_url'] }}" alt="Poster for {{ $movie['title'] }}" loading="lazy" referrerpolicy="no-referrer">
            @endif
            <p>{{ $movie['description'] ?: 'QFilm did not provide an editorial synopsis for this movie.' }}</p>
            @if (! empty($movie['year']))<p>Release year: {{ $movie['year'] }}</p>@endif
            @if (! empty($movie['genres']))<p>Genres: {{ implode(', ', $movie['genres']) }}</p>@endif
            @if (! empty($movie['director']))<p>Director: {{ implode(', ', $movie['director']) }}</p>@endif
            @if (! empty($movie['writers']))<p>Writers: {{ implode(', ', $movie['writers']) }}</p>@endif
            @if (! empty($movie['cast']))<p>Cast: {{ implode(', ', $movie['cast']) }}</p>@endif
            @if (! empty($movie['original_language']))<p>Original language: {{ $movie['original_language'] }}</p>@endif
            @if (! empty($movie['subtitle_languages']))<p>Subtitles: {{ implode(', ', $movie['subtitle_languages']) }}</p>@endif
            @if (! empty($movie['imdb_rating']))<p>Displayed IMDb rating: {{ $movie['imdb_rating'] }}</p>@endif
            <p><a href="{{ $movie['source_url'] }}" target="_blank" rel="noopener noreferrer">{{ $movie['provider'] ?? 'Movie' }} movie details</a></p>
            <form method="POST" action="{{ route('admin.library.movies.import') }}">
                @csrf
                <input type="hidden" name="candidate" value="{{ $token }}">
                <label for="movie-download-variant">Download quality</label>
                <select id="movie-download-variant" name="variant" required>
                    @foreach ($movie['quality_options'] as $index => $variant)
                        <option value="{{ $index }}">{{ $variant['quality'] }}{{ ! empty($variant['displayed_size']) ? ' · '.$variant['displayed_size'] : '' }}</option>
                    @endforeach
                </select>
                @if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
                <button class="source-import-button" type="submit">Resolve and import movie →</button>
            </form>
            <p role="status">The movie becomes playable only after FFprobe and FFmpeg verify and save the media file.</p>
            <a href="{{ route('admin.library.movies.create') }}">Upload a video you own to your private library →</a>
        </section>
    </div>
@endsection
