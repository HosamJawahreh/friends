<div class="season-episode-grid">
    @foreach ($episodes as $episode)
        @php
            $progress = $episode->watchProgress->first();
            $duration = (float) ($progress?->duration_seconds ?? 0);
            $percent = $duration > 0 ? min(100, (int) round($progress->position_seconds / $duration * 100)) : 0;
            $isCurrentEpisode = $currentEpisodeId !== null && $episode->id === $currentEpisodeId;
        @endphp
        <a class="season-episode-card{{ $isCurrentEpisode ? ' is-current' : '' }}"
           href="{{ route('episodes.show', $episode) }}"
           aria-label="Season {{ $seasonNumber }}, Episode {{ $episode->episode_number }}: {{ $episode->title }}"
           @if ($isCurrentEpisode) aria-current="page" @endif>
            <img class="season-episode-poster" src="{{ route('episodes.poster', $episode) }}" alt="" loading="lazy" decoding="async">
            <span class="season-episode-number" aria-hidden="true">{{ str_pad((string) $episode->episode_number, 2, '0', STR_PAD_LEFT) }}</span>
            @if ($percent > 0 && $progress?->completed_at === null)
                <span class="progress-track" aria-hidden="true"><span style="width: {{ $percent }}%"></span></span>
            @endif
        </a>
    @endforeach
</div>
