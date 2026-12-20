@php
    $isMovieUpload = ($kind ?? 'episode') === 'movie';
    $isSeriesEpisodeUpload = ($kind ?? '') === 'series-episodes';
    $uploadLabel = $isMovieUpload ? 'movie' : 'episode';
    $uploadInputId = $isMovieUpload ? 'movie-upload-files' : 'series-episode-upload-files';
@endphp

<section class="admin-panel episode-upload-panel"
         @if ($isMovieUpload) data-movie-upload @elseif ($isSeriesEpisodeUpload) data-series-upload @endif
         data-upload-url="{{ $isMovieUpload ? route('admin.library.movies.store') : route('admin.library.episodes.store') }}"
         data-max-file-size="{{ $isMovieUpload ? 2147483648 : 512000000 }}"
         data-upload-concurrency="{{ $isMovieUpload ? 1 : 2 }}">
    <div class="upload-panel-heading">
        <div>
            <div class="eyebrow">{{ $isMovieUpload ? 'MOVIE NIGHT · PRIVATE COLLECTION' : 'EPISODES · PRIVATE COLLECTION' }}</div>
            <h2>{{ $isMovieUpload ? 'Add movies' : 'Add series episodes' }}</h2>
            <p class="admin-panel-copy">
                {{ $isMovieUpload
                    ? 'Add a title and description for each movie, upload a poster if you have one, then add its MP4. Missing posters are generated automatically.'
                    : 'Choose a series, season, and episode number for each MP4. Existing .poster.webp artwork is kept; missing posters are generated automatically.' }}
            </p>
        </div>
        <span class="upload-size-badge">{{ $isMovieUpload ? 'UP TO 2 GB / MOVIE' : 'UP TO 500 MB / FILE' }}</span>
    </div>

    @if ($isSeriesEpisodeUpload)
        <label class="movie-upload-field series-upload-select">
            TV series
            <select data-series-select required>
                <option value="">Choose a series</option>
                @foreach ($series as $item)
                    @if ($item->is_available && $item->slug !== 'friends')
                        <option value="{{ $item->id }}" data-season-count="{{ $item->season_count }}">{{ $item->title }}</option>
                    @endif
                @endforeach
            </select>
            <span class="optional-label">Friends episodes are managed by the existing Friends library scanner.</span>
        </label>
    @endif

    <div class="upload-dropzone" data-upload-dropzone role="button" tabindex="0" aria-label="Choose or drop MP4 {{ $uploadLabel }} files">
        <input id="{{ $uploadInputId }}" class="upload-file-input sr-only" data-upload-files type="file" accept=".mp4,video/mp4" multiple>
        <span class="upload-drop-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none">
                <path d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5M5 14.5v4A1.5 1.5 0 0 0 6.5 20h11a1.5 1.5 0 0 0 1.5-1.5v-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
        </span>
        <strong>Drop {{ $isMovieUpload ? 'movie files' : 'episode files' }} here</strong>
        <span class="upload-drop-copy">or <label for="{{ $uploadInputId }}">browse your device</label></span>
        <span class="upload-drop-meta">MP4 only · videos are stored privately</span>
    </div>

    <div class="upload-queue-toolbar">
        <p data-upload-summary aria-live="polite">No files selected</p>
        <div class="upload-queue-actions">
            <button class="button button-secondary upload-clear-button" data-upload-clear type="button" disabled>Clear</button>
            <button class="button button-primary upload-start-button" data-upload-start type="button" disabled>Upload {{ $isMovieUpload ? 'movies' : 'episodes' }} <span aria-hidden="true">↑</span></button>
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
    <p class="upload-help-text" data-upload-help role="status">{{ $isMovieUpload ? 'Movies upload one at a time to keep large files reliable.' : 'Two files upload at a time. Each episode is sent separately so progress and errors are clear.' }}</p>
    <button class="text-button upload-refresh-button" data-upload-refresh type="button" hidden>Refresh library <span aria-hidden="true">↻</span></button>
</section>
