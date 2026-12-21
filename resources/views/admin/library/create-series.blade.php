@extends('layouts.app')

@section('title', 'Create a Series')

@section('content')
    <div class="page-shell upload-page library-studio-page">
        <a class="back-link" href="{{ route('admin.library.index') }}"><span aria-hidden="true">←</span> Library Studio</a>

        <section class="library-studio-heading">
            <div class="eyebrow"><span class="eyebrow-dot"></span> PRIVATE LIBRARY · SERIES STUDIO</div>
            <h1>Build a <em>series.</em></h1>
            <p>Start with the series details and season count. Then choose a series and assign each MP4 to its season and episode number.</p>
        </section>

        @if (session('status'))
            <div class="library-studio-status" role="status">{{ session('status') }}</div>
        @endif

        <div class="library-studio-column library-studio-single-column">
            <section class="admin-panel series-create-panel">
                <div class="upload-panel-heading">
                    <div>
                        <div class="eyebrow">STEP 1 · SERIES DETAILS</div>
                        <h2>Create a series entry</h2>
                        <p class="admin-panel-copy">Required: title and number of seasons. Description and poster are optional. For a ten-season show, enter 10; you can add episodes after saving.</p>
                    </div>
                </div>
                <form class="series-create-form" method="POST" action="{{ route('admin.library.series.store') }}" enctype="multipart/form-data">
                    @csrf
                    <label class="movie-upload-field">
                        Series title <span class="required-label">REQUIRED</span>
                        <input name="title" value="{{ old('title') }}" maxlength="255" required autocomplete="off" placeholder="e.g. The Example Show">
                        @error('title') <span class="form-error">{{ $message }}</span> @enderror
                    </label>
                    <label class="movie-upload-field">
                        Number of seasons <span class="required-label">REQUIRED</span>
                        <input name="season_count" type="number" value="{{ old('season_count', 1) }}" min="1" max="99" required>
                        <span class="optional-help">Enter a number from 1 to 99. Episode uploads will use this to limit season choices.</span>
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
                    <button class="button button-primary" type="submit">Save series details <span aria-hidden="true">＋</span></button>
                </form>
            </section>

            @include('admin.episodes.partials.upload-form', [
                'kind' => 'series-episodes',
                'series' => $series,
                'selectedSeriesId' => $selectedSeriesId,
            ])

            <section class="admin-panel library-managed-panel">
                <div class="section-heading">
                    <div>
                        <div class="eyebrow">SERIES ALREADY IN YOUR LIBRARY</div>
                        <h2>Series <span class="admin-count">{{ $series->count() }}</span></h2>
                    </div>
                </div>
                @if ($series->isNotEmpty())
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
                @else
                    <p class="library-studio-empty">Create your first series above. Its episode uploader will be ready on this page.</p>
                @endif
            </section>
        </div>
    </div>
@endsection
