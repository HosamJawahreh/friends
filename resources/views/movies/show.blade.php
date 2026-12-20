@extends('layouts.app')

@section('title', $movie->title)

@section('content')
    <div class="page-shell movie-watch-page"
         data-movie-player-page
         data-progress-url="{{ route('movies.progress', $movie) }}"
         data-resume="{{ $progress && ! $progress->completed_at ? $progress->position_seconds : 0 }}">
        <a class="back-link" href="{{ route('movies.index') }}"><span aria-hidden="true">←</span> All movies</a>

        <div class="movie-watch-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> YOUR PRIVATE MOVIE NIGHT</div>
            <h1>{{ $movie->title }}</h1>
            @if ($movie->description)
                <p class="movie-watch-description">{{ $movie->description }}</p>
            @endif
            <p class="movie-watch-note">Your place is saved privately, so you can pick up whenever you’re ready.</p>
        </div>

        <div class="movie-player-frame">
            <video id="movie-player"
                   aria-label="{{ $movie->title }}"
                   playsinline
                   controls
                   preload="metadata"
                   @if ($movie->poster_path) poster="{{ route('movies.poster', $movie) }}" @endif>
                <source src="{{ route('movies.stream', $movie) }}" type="video/mp4">
                Your browser does not support HTML video.
            </video>
        </div>

        <p class="movie-progress-status" id="movie-progress-status" role="status" aria-live="polite"></p>
    </div>
@endsection
