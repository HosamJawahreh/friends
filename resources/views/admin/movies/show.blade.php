@extends('layouts.app')

@section('title', $movie->title)

@section('content')
    <div class="player-page movie-player-page">
        <a class="back-link" href="{{ route('admin.library.movies.create', ['tab' => 'collection']) }}"><span aria-hidden="true">←</span> Movies</a>

        <div class="player-layout">
            <section class="watch-column">
                @include('player.partials.shared-video-player', [
                    'title' => $movie->title,
                    'streamUrl' => $streamUrl,
                    'posterUrl' => asset('images/backgrounds/non-friends-player-background.webp'),
                    'brandLabel' => 'FRIENDS',
                    'mediaLabel' => 'MOVIE',
                    'loadingLabel' => 'Getting your movie ready',
                    'subtitleUrl' => null,
                    'subtitleAvailable' => false,
                ])

                <div class="player-title-block">
                    <div class="eyebrow">MOVIE DETAILS</div>
                    <h1>{{ $movie->title }}</h1>
                    <p>{{ $movie->description }}</p>
                </div>
            </section>
        </div>

    </div>
@endsection
