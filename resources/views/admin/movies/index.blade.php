@extends('layouts.app')

@section('title', 'Manage movies')

@section('content')
    <div class="page-shell admin-page movie-upload-page">
        <div class="admin-heading">
            <div>
                <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE LIBRARY · ADMIN</div>
                <h1>Movie <em>library.</em></h1>
                <p>Give every movie a title and description, then upload its MP4. Embedded cover art is used when available; FFmpeg generates a fallback cover otherwise.</p>
            </div>
            <a class="button button-secondary" href="{{ route('movies.index') }}">View movies <span aria-hidden="true">→</span></a>
        </div>

        @include('admin.episodes.partials.upload-form', ['season' => null, 'kind' => 'movie'])

        <section class="admin-panel movie-uploaded-panel" aria-labelledby="uploaded-movies-heading">
            <div class="uploaded-episodes-heading">
                <div>
                    <div class="eyebrow">AVAILABLE TO YOUR FAMILY</div>
                    <h2 id="uploaded-movies-heading">Uploaded movies <span>{{ $movies->total() }}</span></h2>
                </div>
                <a class="text-button" href="{{ route('movies.index') }}">Open movie library <span aria-hidden="true">↗</span></a>
            </div>

            @if ($movies->count() === 0)
                <div class="upload-empty-state">
                    <span aria-hidden="true">▶</span>
                    <p>No movies have been uploaded yet. Add MP4 files above and they’ll appear in the private movie library.</p>
                </div>
            @else
                <ul class="movie-upload-list">
                    @foreach ($movies as $movie)
                        <li class="movie-upload-row">
                            <span class="movie-upload-art">
                                @if ($movie->poster_path)
                                    <img src="{{ route('movies.poster', $movie) }}" alt="" loading="lazy">
                                @else
                                    <span aria-hidden="true">▶</span>
                                @endif
                            </span>
                            <span class="movie-upload-copy">
                                <strong>{{ $movie->title }}</strong>
                                @if ($movie->description)
                                    <span class="movie-upload-description">{{ \Illuminate\Support\Str::limit($movie->description, 160) }}</span>
                                @endif
                                <small>{{ $movie->filename }}</small>
                            </span>
                            <span class="movie-upload-ready">READY</span>
                        </li>
                    @endforeach
                </ul>

                {{ $movies->links() }}
            @endif
        </section>
    </div>
@endsection
