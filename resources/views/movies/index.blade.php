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
                        @include('movies.partials.card', ['movie' => $movie])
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
