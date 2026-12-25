@php
    $progress = $movie->watchProgress->first();
    $duration = (float) ($progress?->duration_seconds ?? 0);
    $percent = $duration > 0
        ? min(100, (int) round($progress->position_seconds / $duration * 100))
        : 0;
    $canResume = $progress !== null && $progress->completed_at === null && $progress->position_seconds > 0;
@endphp

<a class="movie-card" href="{{ route('movies.show', $movie) }}" aria-label="{{ $canResume ? 'Resume' : 'Play' }} {{ $movie->title }}">
    <span class="movie-card-art">
        <img src="{{ route('movies.poster', ['movie' => $movie, 'library' => 1]) }}" alt="" loading="lazy">
        <span class="movie-card-play" aria-hidden="true">▶ <small>{{ $canResume ? 'RESUME' : 'PLAY' }}</small></span>
    </span>
    <span class="movie-card-meta">
        <strong>{{ $movie->title }}</strong>
        @if ($movie->description)
            <span class="movie-card-description">{{ \Illuminate\Support\Str::limit($movie->description, 110) }}</span>
        @endif
        <small>{{ $canResume ? 'Continue watching' : 'Ready when you are' }}</small>
        @if ($percent > 0 && $canResume)
            <span class="progress-track"><span style="width: {{ $percent }}%"></span></span>
        @endif
    </span>
</a>
