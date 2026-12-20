@extends('layouts.app')

@section('title', $movie->title)

@section('content')
    <div class="player-page movie-player-page"
         data-progress-url="{{ route('movies.progress', $movie) }}"
         data-resume="{{ $progress && ! $progress->completed_at ? $progress->position_seconds : 0 }}"
         data-next-url=""
         data-autoplay="0"
         data-media-kind="movie">
        <a class="back-link" href="{{ route('movies.index', ['type' => 'movies']) }}"><span aria-hidden="true">←</span> All movies</a>

        <div class="player-layout">
            <section class="watch-column">
                @include('player.partials.shared-video-player', [
                    'title' => $movie->title,
                    'streamUrl' => $movie->public_stream_path
                        ? asset($movie->public_stream_path)
                        : route('movies.stream', $movie),
                    'posterUrl' => route('movies.poster', $movie),
                    'brandLabel' => 'FRIENDS',
                    'mediaLabel' => 'MOVIE',
                    'loadingLabel' => 'Getting your movie ready',
                    'subtitleUrl' => null,
                    'subtitleAvailable' => false,
                ])

                <div class="player-title-block">
                    <div class="eyebrow">YOUR PRIVATE MOVIE NIGHT</div>
                    <h1>{{ $movie->title }}</h1>
                    @if ($movie->description)
                        <p>{{ $movie->description }}</p>
                    @endif
                    @can('manage-users')
                        <p>
                            <a class="next-episode-link" href="{{ route('admin.library.movies.diagnostic', $movie) }}" target="_blank">
                                Diagnose this movie stream <span aria-hidden="true">↗</span>
                            </a>
                        </p>
                    @endcan
                </div>
            </section>
        </div>
    </div>
@endsection
