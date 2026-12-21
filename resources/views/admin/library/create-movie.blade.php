@extends('layouts.app')

@section('title', 'Add a Movie')

@section('content')
    <div class="page-shell upload-page library-studio-page">
        <a class="back-link" href="{{ route('admin.library.index') }}"><span aria-hidden="true">←</span> Library Studio</a>

        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE LIBRARY · MOVIE STUDIO</div>
            <h1>Add a <em>movie.</em></h1>
            <p>Add one movie at a time with its title, a short description, and optional poster. A movie can be up to 2 GB; uploads are chunked and can resume after an interruption.</p>
        </section>

        @if (session('status'))
            <div class="library-studio-status" role="status">{{ session('status') }}</div>
        @endif

        <div class="library-studio-column library-studio-single-column">
            @include('admin.episodes.partials.upload-form', ['kind' => 'movie'])

            <section class="admin-panel library-managed-panel">
                <div class="section-heading">
                    <div>
                        <div class="eyebrow">IN YOUR COLLECTION</div>
                        <h2>Movies <span class="admin-count">{{ $movies->total() }}</span></h2>
                    </div>
                </div>
                @if ($movies->isNotEmpty())
                    <ul class="library-managed-list">
                        @foreach ($movies as $movie)
                            <li class="library-managed-row">
                                <span class="library-managed-art"><img src="{{ route('movies.poster', $movie) }}" alt="" loading="lazy"></span>
                                <span class="library-managed-copy">
                                    <strong>{{ $movie->title }}</strong>
                                    @if ($movie->description)
                                        <small>{{ $movie->description }}</small>
                                    @endif
                                    <small>{{ $movie->filename }}</small>
                                </span>
                                <span class="library-managed-actions">
                                    <span class="library-managed-kind">MOVIE</span>
                                    <form method="POST" action="{{ route('admin.library.movies.prepare', $movie) }}">
                                        @csrf
                                        <button class="text-button" type="submit">Prepare for browser <span aria-hidden="true">↻</span></button>
                                    </form>
                                    <a class="text-button" href="{{ route('admin.library.movies.show', $movie) }}">View <span aria-hidden="true">→</span></a>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    {{ $movies->links() }}
                @else
                    <p class="library-studio-empty">Your uploaded movies will appear here.</p>
                @endif
            </section>
        </div>
    </div>
@endsection
