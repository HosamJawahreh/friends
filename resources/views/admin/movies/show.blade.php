@extends('layouts.app')

@section('title', $movie->title)

@section('content')
    <div class="player-page movie-player-page">
        <a class="back-link" href="{{ route('admin.library.index') }}"><span aria-hidden="true">←</span> Library Studio</a>

        @if (session('status'))
            <div class="library-studio-status" role="status">{{ session('status') }}</div>
        @endif
        @if ($errors->has('subtitle'))
            <p class="form-error" role="alert">{{ $errors->first('subtitle') }}</p>
        @endif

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
                    <div class="eyebrow">ADMIN MOVIE VIEW</div>
                    <h1>{{ $movie->title }}</h1>
                    <p>{{ $movie->description }}</p>
                </div>
            </section>
        </div>

        <div class="admin-movie-actions">
            @if (! $movie->subtitle_path)
                <form method="POST" action="{{ route('admin.library.movies.retry-subtitles', $movie) }}">
                    @csrf
                    <button class="button button-secondary" type="submit">Retry Arabic subtitles</button>
                </form>
            @endif
            <a class="button button-secondary" href="{{ route('admin.library.movies.edit', $movie) }}">Edit movie</a>
            <form method="POST" action="{{ route('admin.library.movies.destroy', $movie) }}" onsubmit="return confirm('Delete this movie and its private file?')">
                @csrf
                @method('DELETE')
                <button class="button button-danger" type="submit">Delete movie</button>
            </form>
        </div>
    </div>
@endsection
