<div class="season-episode-grid">
    @foreach ($episodes as $episode)
        @php
            $progress = $episode->watchProgress->first();
            $duration = (float) ($progress?->duration_seconds ?? 0);
            $percent = $duration > 0 ? min(100, (int) round($progress->position_seconds / $duration * 100)) : 0;
            $isCurrentEpisode = $currentEpisodeId !== null && $episode->id === $currentEpisodeId;
            $isWatched = $progress?->completed_at !== null;
            $isInProgress = $percent > 0 && ! $isWatched;
            $stateLabel = $isCurrentEpisode ? 'Currently playing' : ($isWatched ? 'Watched' : ($isInProgress ? 'In progress' : null));
        @endphp
        <a class="season-episode-card{{ $isCurrentEpisode ? ' is-current' : '' }}{{ $isWatched ? ' is-watched' : '' }}{{ $isInProgress ? ' is-in-progress' : '' }}"
           href="{{ route('episodes.show', $episode) }}"
           aria-label="Season {{ $seasonNumber }}, Episode {{ $episode->episode_number }}: {{ $episode->title }}{{ $stateLabel ? ' ('.$stateLabel.')' : '' }}"
           @if ($isCurrentEpisode) aria-current="page" @endif>
            <span class="episode-card-dots" aria-hidden="true"><i></i><i></i><i></i></span>
            <span class="season-episode-number" aria-hidden="true">{{ str_pad((string) $episode->episode_number, 2, '0', STR_PAD_LEFT) }}</span>
            @unless ($isCurrentEpisode)
                <span class="episode-card-play-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                </span>
            @endunless
            @if ($isCurrentEpisode)
                <span class="episode-card-indicator is-current" aria-hidden="true">
                    <svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                </span>
            @elseif ($isWatched)
                <span class="episode-card-indicator is-watched" aria-hidden="true">✓</span>
            @endif
            <span class="progress-track{{ $isWatched ? ' is-complete' : '' }}" aria-hidden="true">
                <span style="width: {{ $isWatched ? 100 : $percent }}%"></span>
            </span>
        </a>
    @endforeach
</div>

<ul class="episode-status-legend" aria-label="Episode status legend">
    <li>
        <span class="episode-legend-indicator is-current" aria-hidden="true">
            <svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
        </span>
        <span>Currently Playing</span>
    </li>
    <li>
        <span class="episode-legend-indicator is-watched" aria-hidden="true">✓</span>
        <span>Watched</span>
    </li>
    <li>
        <span class="episode-legend-progress" aria-hidden="true"><i></i></span>
        <span>In Progress</span>
    </li>
</ul>
