@extends('layouts.app')

@section('title', 'Library Studio')

@section('content')
    <div class="page-shell upload-page library-studio-page">
        <a class="back-link" href="{{ route('movies.index') }}"><span aria-hidden="true">←</span> Friends TV library</a>

        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE LIBRARY · ADMIN STUDIO</div>
            <h1>Make room for <em>movie night.</em></h1>
            <p>Add films with their details, set the season count for each series, and file every episode by season and episode number. Everything appears in Friends TV automatically.</p>
        </section>

        @if (session('status'))
            <div class="library-studio-status" role="status">{{ session('status') }}</div>
        @endif

        <div class="library-studio-columns">
            <div class="library-studio-column">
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
                                        <a class="text-button" href="{{ route('admin.library.movies.diagnostic', $movie) }}" target="_blank">Diagnose <span aria-hidden="true">↗</span></a>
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

            <div class="library-studio-column">
                <section class="admin-panel series-create-panel">
                    <div class="upload-panel-heading">
                        <div>
                            <div class="eyebrow">BUILD A SERIES COLLECTION</div>
                            <h2>Create a series</h2>
                            <p class="admin-panel-copy">Add the series details and season count first. Then assign every uploaded episode to its season and episode number.</p>
                        </div>
                    </div>
                    <form class="series-create-form" method="POST" action="{{ route('admin.library.series.store') }}" enctype="multipart/form-data">
                        @csrf
                        <label class="movie-upload-field">
                            Series title
                            <input name="title" value="{{ old('title') }}" maxlength="255" required placeholder="e.g. The Example Show">
                            @error('title') <span class="form-error">{{ $message }}</span> @enderror
                        </label>
                        <label class="movie-upload-field">
                            Number of seasons
                            <input name="season_count" type="number" value="{{ old('season_count', 1) }}" min="1" max="99" required>
                            @error('season_count') <span class="form-error">{{ $message }}</span> @enderror
                        </label>
                        <label class="movie-upload-field">
                            Description <span class="optional-label">OPTIONAL</span>
                            <textarea name="description" maxlength="2000" rows="3" placeholder="A short introduction for your family">{{ old('description') }}</textarea>
                            @error('description') <span class="form-error">{{ $message }}</span> @enderror
                        </label>
                        <label class="movie-upload-field">
                            Series poster <span class="optional-label">OPTIONAL · JPG, PNG, WEBP · 10 MB MAX</span>
                            <input type="file" name="poster" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                            @error('poster') <span class="form-error">{{ $message }}</span> @enderror
                        </label>
                        <button class="button button-primary" type="submit">Create series <span aria-hidden="true">＋</span></button>
                    </form>
                </section>

                @include('admin.episodes.partials.upload-form', ['kind' => 'series-episodes', 'series' => $series])

                <section class="admin-panel library-managed-panel">
                    <div class="section-heading">
                        <div>
                            <div class="eyebrow">SERIES ALREADY IN YOUR LIBRARY</div>
                            <h2>Series <span class="admin-count">{{ $series->count() }}</span></h2>
                        </div>
                    </div>
                    <ul class="library-managed-list">
                        @foreach ($series as $item)
                            <li class="library-managed-row">
                                <span class="library-managed-art"><img src="{{ route('series.poster', $item) }}" alt="" loading="lazy"></span>
                                <span class="library-managed-copy">
                                    <strong>{{ $item->title }}</strong>
                                    <small>{{ $item->season_count }} {{ $item->season_count === 1 ? 'season' : 'seasons' }} · {{ $item->available_episodes_count }} {{ $item->available_episodes_count === 1 ? 'episode' : 'episodes' }} available</small>
                                </span>
                                <span class="library-managed-kind">SERIES</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            </div>
        </div>
    </div>
@endsection
