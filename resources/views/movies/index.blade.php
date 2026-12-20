@extends('layouts.app')

@section('title', 'Movies')

@section('content')
    <div class="page-shell movies-page">
        <section class="movies-heading">
            <div>
                <div class="eyebrow"><span class="eyebrow-dot"></span> YOUR PRIVATE MOVIE COLLECTION</div>
                <h1>Movie <em>night.</em></h1>
                <p>Favorites to enjoy together, whenever you like.</p>
            </div>
            @can('manage-users')
                <a class="button button-primary" href="{{ route('admin.movies.index') }}">Add movies <span aria-hidden="true">↑</span></a>
            @endcan
        </section>

        <section class="content-section movie-library" aria-labelledby="movie-library-heading">
            <div class="section-heading library-heading">
                <div>
                    <div class="eyebrow">PICK SOMETHING TO WATCH</div>
                    <h2 id="movie-library-heading">Your movies</h2>
                </div>
                <form class="search-form" method="GET" action="{{ route('movies.index') }}" role="search">
                    <label class="sr-only" for="movie-search">Search movies</label>
                    <span aria-hidden="true">⌕</span>
                    <input id="movie-search" name="q" value="{{ $search }}" placeholder="Search your movies..." autocomplete="off">
                    @if ($search !== '')
                        <a class="clear-search" href="{{ route('movies.index') }}" aria-label="Clear search">×</a>
                    @endif
                </form>
            </div>

            @if ($movies->count() > 0)
                <div class="movie-grid">
                    @foreach ($movies as $movie)
                        @php
                            $progress = $movie->watchProgress->first();
                            $duration = (float) ($progress?->duration_seconds ?? 0);
                            $percent = $duration > 0
                                ? min(100, (int) round($progress->position_seconds / $duration * 100))
                                : 0;
                            $canResume = $progress !== null && $progress->completed_at === null && $progress->position_seconds > 0;
                        @endphp
                        <a class="movie-card" href="{{ route('movies.show', $movie) }}" aria-label="{{ $canResume ? 'Resume' : 'Play' }} {{ $movie->title }}">
                            <span class="movie-card-art">
                                @if ($movie->poster_path)
                                    <img src="{{ route('movies.poster', $movie) }}" alt="" loading="lazy">
                                @else
                                    <span class="movie-poster-fallback" aria-hidden="true">
                                        <span>YOUR MOVIE NIGHT</span>
                                        <strong>{{ $movie->title }}</strong>
                                    </span>
                                @endif
                                <span class="movie-card-play" aria-hidden="true">▶ <small>{{ $canResume ? 'RESUME' : 'PLAY' }}</small></span>
                            </span>
                            <span class="movie-card-meta">
                                <strong>{{ $movie->title }}</strong>
                                @if ($movie->description)
                                    <span class="movie-card-description">{{ \Illuminate\Support\Str::limit($movie->description, 110) }}</span>
                                @endif
                                <small>{{ $canResume ? 'Continue watching' : 'Ready when you are' }}</small>
                                @if ($percent > 0 && $canResume)
                                    <span class="progress-track"><span style="width: {{ $percent }}%"></span></span>
                                @endif
                            </span>
                        </a>
                    @endforeach
                </div>

                {{ $movies->links() }}
            @else
                <div class="empty-state movie-empty-state">
                    <span class="empty-icon" aria-hidden="true">▶</span>
                    <div class="eyebrow">{{ $search !== '' ? 'NO MATCHES THIS TIME' : 'READY WHEN YOU ARE' }}</div>
                    <h3>{{ $search !== '' ? 'No movies found.' : 'Your movie night starts here.' }}</h3>
                    <p>
                        {{ $search !== ''
                            ? 'Try another title or filename.'
                            : 'Movies added by your family will appear here with their own titles and descriptions.' }}
                    </p>
                    @can('manage-users')
                        @if ($search === '')
                            <a class="button button-secondary" href="{{ route('admin.movies.index') }}">Upload the first movie <span aria-hidden="true">→</span></a>
                        @endif
                    @endcan
                </div>
            @endif
        </section>
    </div>
@endsection
