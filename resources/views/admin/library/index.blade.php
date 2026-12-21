@extends('layouts.app')

@section('title', 'Library Studio')

@section('content')
    <div class="page-shell upload-page library-studio-page">
        <a class="back-link" href="{{ route('friends-library.index') }}"><span aria-hidden="true">←</span> Friends Library</a>

        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE LIBRARY · ADMIN STUDIO</div>
            <h1>Library <em>Studio.</em></h1>
            <p>Choose a focused workspace to add a movie or build a series collection. Your media stays private and appears in Friends Library when ready.</p>
        </section>

        @if (session('status'))
            <div class="library-studio-status" role="status">{{ session('status') }}</div>
        @endif

        <div class="library-studio-action-grid">
            <a class="library-studio-action-card" href="{{ route('admin.library.movies.create') }}">
                <span class="eyebrow">MOVIES · {{ $movieCount }} IN LIBRARY</span>
                <strong>Add a movie</strong>
                <span>Upload one MP4 up to 2 GB with a title, description, and optional poster. Large uploads can resume.</span>
                <span class="library-studio-action-link">Open movie studio <span aria-hidden="true">→</span></span>
            </a>
            <a class="library-studio-action-card" href="{{ route('admin.library.series.create') }}">
                <span class="eyebrow">SERIES · {{ $seriesCount }} IN LIBRARY</span>
                <strong>Create a series</strong>
                <span>Set its title and season count, then file each episode by season and episode number. Episodes can be up to 2 GB.</span>
                <span class="library-studio-action-link">Open series studio <span aria-hidden="true">→</span></span>
            </a>
        </div>

        <section class="admin-panel library-studio-overview">
            <div>
                <div class="eyebrow">COLLECTION OVERVIEW</div>
                <h2>Your private library</h2>
                <p>{{ $movieCount }} {{ $movieCount === 1 ? 'movie' : 'movies' }} · {{ $seriesCount }} {{ $seriesCount === 1 ? 'series' : 'series' }} · {{ $episodeCount }} available {{ $episodeCount === 1 ? 'episode' : 'episodes' }}</p>
            </div>
            <a class="button button-secondary" href="{{ route('friends-library.index') }}">Browse Friends Library <span aria-hidden="true">↗</span></a>
        </section>
    </div>
@endsection
