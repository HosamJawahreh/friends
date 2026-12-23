@php
    $isMovieUpload = ($kind ?? 'episode') === 'movie';
    $isSeriesEpisodeUpload = ($kind ?? '') === 'series-episodes';
    $uploadLabel = $isMovieUpload ? 'movie' : 'episode';
    $uploadInputId = $isMovieUpload ? 'movie-upload-files' : 'series-episode-upload-files';
@endphp

<section class="admin-panel episode-upload-panel"
         @if ($isMovieUpload) data-movie-upload @elseif ($isSeriesEpisodeUpload) data-series-upload @endif
         data-upload-url="{{ $isMovieUpload ? route('admin.library.movies.store') : route('admin.library.episodes.store') }}"
         data-upload-session-url="{{ $isMovieUpload ? route('admin.library.movies.uploads.store') : route('admin.library.series.uploads.store') }}"
         data-upload-chunk-size="{{ \App\Support\ResumableUpload::CHUNK_SIZE }}"
         data-max-file-size="2147483648"
         data-upload-concurrency="1">
    <div class="upload-panel-heading">
        <div>
            <div class="eyebrow">{{ $isMovieUpload ? 'MOVIE NIGHT · PRIVATE COLLECTION' : 'EPISODES · PRIVATE COLLECTION' }}</div>
            <h2>{{ $isMovieUpload ? 'Add a movie' : 'Add series episodes' }}</h2>
            <p class="admin-panel-copy">
                {{ $isMovieUpload
                    ? 'Enter a title and description, choose an optional poster, then upload one MP4. Large uploads can resume after a connection drop or page reload.'
                    : 'Choose a series, season, and episode number for each MP4. Episodes up to 2 GB upload in resumable chunks and can continue after a connection drop or page reload.' }}
            </p>
        </div>
        <span class="upload-size-badge">{{ $isMovieUpload ? 'UP TO 2 GB / MOVIE' : 'UP TO 2 GB / EPISODE' }}</span>
    </div>

    @if ($isMovieUpload)
        <form class="movie-upload-form" method="POST" action="{{ route('admin.library.movies.store', ['tab' => 'upload']) }}" enctype="multipart/form-data" data-movie-upload-form>
            @csrf
            <input type="hidden" name="tab" value="upload">
            <div class="movie-upload-fields movie-upload-fields--form">
                <label class="movie-upload-field">
                    Movie title
                    <input name="title" value="{{ old('title') }}" maxlength="255" required autocomplete="off" placeholder="Enter the movie name">
                    @error('title') <span class="form-error">{{ $message }}</span> @enderror
                </label>
                <label class="movie-upload-field">
                    Poster <span class="optional-label">OPTIONAL · JPG, PNG, WEBP · 10 MB MAX</span>
                    <input type="file" name="poster" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                    @error('poster') <span class="form-error">{{ $message }}</span> @enderror
                </label>
                <label class="movie-upload-field movie-upload-field--wide">
                    Description
                    <textarea name="description" maxlength="2000" rows="3" required placeholder="Write a short summary for your family">{{ old('description') }}</textarea>
                    @error('description') <span class="form-error">{{ $message }}</span> @enderror
                </label>
            </div>
    @endif

    @if ($isSeriesEpisodeUpload)
        <label class="movie-upload-field series-upload-select">
            TV series
            <select data-series-select required>
                <option value="">Choose a series</option>
                @foreach ($series as $item)
                    @if ($item->is_available && $item->slug !== 'friends')
                        <option value="{{ $item->id }}" data-season-count="{{ $item->season_count }}" @selected((int) $selectedSeriesId === $item->id)>{{ $item->title }}</option>
                    @endif
                @endforeach
            </select>
            <span class="optional-label">Friends episodes stay on the existing Friends library scanner.</span>
        </label>
    @endif

    <div class="upload-dropzone" data-upload-dropzone role="button" tabindex="0" aria-label="Choose or drop MP4 {{ $uploadLabel }} files">
        <input id="{{ $uploadInputId }}" class="upload-file-input sr-only" data-upload-files type="file" accept=".mp4,video/mp4" @if ($isMovieUpload) name="movie" required @else multiple @endif>
        <span class="upload-drop-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none">
                <path d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5M5 14.5v4A1.5 1.5 0 0 0 6.5 20h11a1.5 1.5 0 0 0 1.5-1.5v-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
        </span>
        <strong>Drop {{ $isMovieUpload ? 'one movie MP4' : 'episode files' }} here</strong>
        <span class="upload-drop-copy">or <label for="{{ $uploadInputId }}">browse your device</label></span>
        <span class="upload-drop-meta">MP4 only · videos are stored privately</span>
    </div>
    @if ($isMovieUpload)
        @error('movie') <span class="form-error">{{ $message }}</span> @enderror
    @endif

    <div class="upload-queue-toolbar">
        <p data-upload-summary aria-live="polite">No files selected</p>
        <div class="upload-queue-actions">
            <button class="button button-secondary upload-clear-button" data-upload-clear type="button" disabled>Clear</button>
            <button class="button button-primary upload-start-button" data-upload-start type="{{ $isMovieUpload ? 'submit' : 'button' }}" @unless ($isMovieUpload) disabled @endunless>Upload {{ $isMovieUpload ? 'movie' : 'episodes' }} <span aria-hidden="true">↑</span></button>
        </div>
    </div>

    <div class="upload-overall" data-upload-overall hidden>
        <div class="upload-overall-heading">
            <span data-upload-progress-label>Ready to upload</span>
            <span data-upload-progress-value>0%</span>
        </div>
        <div class="upload-progress-track" aria-hidden="true"><span data-upload-progress-bar></span></div>
    </div>

    <ol class="upload-file-list" data-upload-file-list aria-label="Selected {{ $uploadLabel }} files"></ol>
    <p class="upload-help-text" data-upload-help role="status">{{ $isMovieUpload ? 'Movies upload in small private chunks. If interrupted, select the same file again to resume; chunking improves reliability, not internet speed.' : 'Episodes upload one at a time in small private chunks. If interrupted, reselect the same file and episode details to resume.' }}</p>
    <button class="text-button upload-refresh-button" data-upload-refresh type="button" hidden>Refresh library <span aria-hidden="true">↻</span></button>
    @if ($isMovieUpload)
        </form>
    @endif
</section>
