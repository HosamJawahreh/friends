@php
    $isMovie = $item->media_type === 'movie';
    $progress = $item->progress;
    $position = (float) ($progress?->position_seconds ?? 0);
    $canResume = $progress !== null && $progress->completed_at === null && $position > 0;
    $href = $isMovie
        ? route('movies.show', $item->id)
        : ($item->resume_episode
            ? route('episodes.show', $item->resume_episode)
            : route('series.show', $item->slug));
    $posterUrl = $isMovie
        ? route('movies.poster', ['movie' => $item->id, 'library' => 1])
        : route('series.poster', $item->slug);
@endphp

<a class="movie-card library-media-card" href="{{ $href }}" aria-label="{{ $canResume ? 'Resume' : 'Open' }} {{ $item->title }}">
    <span class="movie-card-art{{ $isMovie ? ' movie-media-art' : ' series-media-art' }}">
        <img src="{{ $posterUrl }}" alt="" loading="lazy">
    </span>
    <span class="movie-card-meta">
        <strong>{{ $item->title }}</strong>
        @if ($canResume)
            <span class="library-card-state">Continue watching</span>
        @endif
    </span>
</a>
