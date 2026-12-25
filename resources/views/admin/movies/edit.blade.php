@extends('layouts.app')

@section('title', 'Edit '.$movie->title)

@section('content')
    <div class="page-shell admin-page">
        <a class="back-link" href="{{ route('admin.library.movies.show', $movie) }}"><span aria-hidden="true">←</span> Back to movie</a>

        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> ADMIN · MOVIE DETAILS</div>
            <h1>Edit <em>movie.</em></h1>
        </section>

        <section class="admin-panel">
            <form method="POST" action="{{ route('admin.library.movies.refresh-metadata', $movie) }}">
                @csrf
                <button class="text-button" type="submit">Refresh official metadata and poster <span aria-hidden="true">↻</span></button>
                @error('metadata') <span class="form-error">{{ $message }}</span> @enderror
            </form>
        </section>

        <section class="admin-panel">
            <form class="series-create-form" method="POST" action="{{ route('admin.library.movies.update', $movie) }}" enctype="multipart/form-data">
                @csrf
                @method('PATCH')

                <label class="movie-upload-field">
                    Movie title
                    <input name="title" value="{{ old('title', $movie->title) }}" maxlength="255" required>
                    @error('title') <span class="form-error">{{ $message }}</span> @enderror
                </label>

                <label class="movie-upload-field">
                    Description
                    <textarea name="description" maxlength="2000" rows="5" required>{{ old('description', $movie->description) }}</textarea>
                    @error('description') <span class="form-error">{{ $message }}</span> @enderror
                </label>

                <label class="movie-upload-field">
                    Replace poster <span class="optional-label">OPTIONAL · JPG, PNG, WEBP · 10 MB MAX</span>
                    <input type="file" name="poster" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                    @error('poster') <span class="form-error">{{ $message }}</span> @enderror
                </label>

                <button class="button button-primary" type="submit">Save changes</button>
            </form>
        </section>

        <form class="admin-movie-delete-form" method="POST" action="{{ route('admin.library.movies.destroy', $movie) }}" onsubmit="return confirm('Delete this movie and its private file?')">
            @csrf
            @method('DELETE')
            <button class="button button-danger" type="submit">Delete movie</button>
        </form>
    </div>
@endsection
