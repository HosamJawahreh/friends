@extends('layouts.app')

@section('title', $movie->title)

@section('content')
    <div class="player-page movie-player-page"
         data-progress-url="{{ route('movies.progress', $movie) }}"
         data-resume="{{ $progress && ! $progress->completed_at ? $progress->position_seconds : 0 }}"
         data-next-url=""
         data-media-kind="movie">
        <a class="back-link" href="{{ route('home', ['type' => 'movies']) }}"><span aria-hidden="true">←</span> All movies</a>

        <div class="player-layout">
            <section class="watch-column">
                @include('player.partials.shared-video-player', [
                    'title' => $movie->title,
                    'streamUrl' => route('movies.stream', $movie),
                    'posterUrl' => asset('images/backgrounds/non-friends-player-background.webp'),
                    'brandLabel' => 'FRIENDS',
                    'mediaLabel' => 'MOVIE',
                    'subtitleUrl' => $subtitleUrl,
                    'subtitleAvailable' => $subtitleUrl !== null,
                    'subtitleLanguage' => $subtitleLanguage,
                    'subtitleLabel' => $subtitleLabel,
                    'subtitleChoice' => $selectedSubtitleChoice,
                    'subtitleStyle' => ($movie->source_metadata['selected_provider'] ?? $movie->source_metadata['provider'] ?? null) === 'Filmohub'
                        ? 'filmohub'
                        : 'default',
                ])
                @include('player.partials.media-actions', [
                    'favoriteRoutePrefix' => 'movies',
                    'favoriteModel' => $movie,
                    'isFavorited' => $isFavorited,
                    'mediaModel' => $movie,
                    'mediaRoutePrefix' => 'movies',
                    'subtitleSearchUrl' => route('movies.subtitle-search', $movie),
                    'subtitleSelectUrl' => route('movies.subtitle-select', $movie),
                    'videoDownloadUrl' => route('movies.download', $movie),
                    'legacySubtitleUrl' => $legacySubtitleUrl,
                    'legacySubtitleLanguage' => $legacySubtitleLanguage,
                    'legacySubtitleIsOriginal' => $legacySubtitleIsOriginal,
                    'embeddedSubtitleStreams' => $embeddedSubtitleStreams,
                    'burnedInLanguage' => $burnedInLanguage,
                    'subtitleInspectionAvailable' => $subtitleInspectionAvailable,
                    'subtitleTracks' => $subtitleTracks,
                    'selectedSubtitleChoice' => $selectedSubtitleChoice,
                    'subtitleLanguages' => $subtitleLanguages,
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
