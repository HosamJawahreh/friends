@extends('layouts.app')

@section('title', $movie->title)

@section('content')
    <div class="player-page movie-player-page"
         data-progress-url="{{ route('movies.progress', $movie) }}"
         data-resume="{{ $progress && ! $progress->completed_at ? $progress->position_seconds : 0 }}"
         data-next-url=""
         data-media-kind="movie">
        <a class="back-link" href="{{ route('friends-library.index', ['type' => 'movies']) }}"><span aria-hidden="true">←</span> All movies</a>

        <div class="player-layout">
            <section class="watch-column">
                @include('player.partials.shared-video-player', [
                    'title' => $movie->title,
                    'streamUrl' => route('movies.stream', $movie),
                    'posterUrl' => asset('images/backgrounds/non-friends-player-background.webp'),
                    'brandLabel' => 'FRIENDS',
                    'mediaLabel' => 'MOVIE',
                    'subtitleUrl' => $movie->subtitle_path ? route('movies.subtitle', $movie) : null,
                    'subtitleAvailable' => (bool) $movie->subtitle_path,
                    'subtitleLanguage' => $movie->subtitle_language ?? 'en',
                    'subtitleLabel' => $movie->subtitle_language === 'ar' ? 'Arabic' : 'Subtitles',
                    'subtitleStyle' => ($movie->source_metadata['selected_provider'] ?? $movie->source_metadata['provider'] ?? null) === 'Filmohub'
                        ? 'filmohub'
                        : 'default',
                ])

                <div class="player-title-block">
                    <div class="eyebrow">YOUR PRIVATE MOVIE NIGHT</div>
                    <h1>{{ $movie->title }}</h1>
                    @if ($movie->description)
                        <p>{{ $movie->description }}</p>
                    @endif
                </div>
            </section>
        </div>
    </div>
@endsection
