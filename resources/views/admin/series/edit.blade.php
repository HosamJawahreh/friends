@extends('layouts.app')

@section('title', 'Edit '.$series->title)

@section('content')
    <div class="page-shell admin-page">
        <a class="back-link" href="{{ route('admin.library.series.create', ['tab' => 'collection']) }}"><span aria-hidden="true">←</span> Back to series</a>

        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> ADMIN · SERIES DETAILS</div>
            <h1>Edit <em>series.</em></h1>
        </section>

        @if ($errors->has('series'))
            <div class="library-studio-status" role="alert">{{ $errors->first('series') }}</div>
        @endif

        <section class="admin-panel">
            <form class="series-create-form" method="POST" action="{{ route('admin.library.series.update', $series) }}" enctype="multipart/form-data">
                @csrf
                @method('PATCH')

                <label class="movie-upload-field">
                    Series title
                    <input name="title" value="{{ old('title', $series->title) }}" maxlength="255" required>
                    @error('title') <span class="form-error">{{ $message }}</span> @enderror
                </label>

                <label class="movie-upload-field">
                    Description
                    <textarea name="description" maxlength="2000" rows="5">{{ old('description', $series->description) }}</textarea>
                    @error('description') <span class="form-error">{{ $message }}</span> @enderror
                </label>

                <label class="movie-upload-field">
                    Number of seasons
                    <input type="number" name="season_count" value="{{ old('season_count', $series->season_count) }}" min="1" max="99" required>
                    @error('season_count') <span class="form-error">{{ $message }}</span> @enderror
                </label>

                <label class="movie-upload-field">
                    Replace poster <span class="optional-label">OPTIONAL · JPG, PNG, WEBP · 10 MB MAX</span>
                    <input type="file" name="poster" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                    @error('poster') <span class="form-error">{{ $message }}</span> @enderror
                </label>

                <label class="movie-upload-field">
                    @if ($series->slug === 'friends')
                        <input type="hidden" name="is_available" value="1">
                        Friends is always available in the library
                    @else
                        <input type="hidden" name="is_available" value="0">
                        <input type="checkbox" name="is_available" value="1" @checked(old('is_available', $series->is_available))>
                        Series is available in the library
                    @endif
                    @error('is_available') <span class="form-error">{{ $message }}</span> @enderror
                </label>

                <button class="button button-primary" type="submit">Save changes</button>
            </form>
        </section>

        @unless ($series->slug === 'friends')
            <form class="admin-movie-delete-form" method="POST" action="{{ route('admin.library.series.destroy', $series) }}" onsubmit="return confirm('Delete this series and all its episodes? Private media files will be kept.')">
                @csrf
                @method('DELETE')
                <button class="button button-danger" type="submit">Delete series</button>
            </form>
        @endunless
    </div>
@endsection
