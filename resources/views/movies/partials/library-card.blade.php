@php
    $isMovie = $item->media_type === 'movie';
    $progress = $item->progress;
    $duration = (float) ($progress?->duration_seconds ?? 0);
    $position = (float) ($progress?->position_seconds ?? 0);
    $percent = $duration > 0 ? min(100, (int) round($position / $duration * 100)) : 0;
    $canResume = $progress !== null && $progress->completed_at === null && $position > 0;
    $href = $isMovie
        ? route('movies.show', $item->id)
        : ($item->resume_episode
            ? route('episodes.show', $item->resume_episode)
            : route('series.show', $item->slug));
    $posterUrl = $isMovie
        ? route('movies.poster', $item->id)
        : route('series.poster', $item->slug);
@endphp

<a class="movie-card library-media-card" href="{{ $href }}" aria-label="{{ $canResume ? 'Resume' : 'Open' }} {{ $item->title }}">
    <span class="movie-card-art{{ $isMovie ? '' : ' series-media-art' }}">
        <img src="{{ $posterUrl }}" alt="" loading="lazy">
        <span class="library-media-type">{{ $isMovie ? 'MOVIE' : 'SERIES' }}</span>
        <span class="movie-card-play" aria-hidden="true">▶ <small>{{ $canResume ? 'RESUME' : ($isMovie ? 'PLAY' : 'OPEN') }}</small></span>
    </span>
    <span class="movie-card-meta">
        <strong>{{ $item->title }}</strong>
        @if ($item->description)
            <span class="movie-card-description">{{ \Illuminate\Support\Str::limit($item->description, 110) }}</span>
        @endif
        <small>{{ $canResume ? 'Continue watching' : ($isMovie ? 'Ready when you are' : 'Browse seasons and episodes') }}</small>
        @if ($percent > 0 && $canResume)
            <span class="progress-track"><span style="width: {{ $percent }}%"></span></span>
        @endif
    </span>
</a>
