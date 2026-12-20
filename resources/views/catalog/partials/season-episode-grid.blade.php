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
           @if ($isCurrentEpisode) aria-current="page" @endif>
            <span class="season-episode-art">
                <img src="{{ route('episodes.poster', $episode) }}" alt="" loading="lazy">
                <span class="season-episode-code" aria-hidden="true">S{{ str_pad((string) $seasonNumber, 2, '0', STR_PAD_LEFT) }}E{{ str_pad((string) $episode->episode_number, 2, '0', STR_PAD_LEFT) }}</span>
                <span class="season-episode-play" aria-hidden="true">▶</span>
            </span>
            <span class="season-episode-copy">
                <span class="season-episode-heading">
                    <strong>{{ $episode->episode_number }}. {{ $episode->title }}</strong>
                </span>
                @if ($isCurrentEpisode)
                    <span class="season-episode-current">NOW PLAYING</span>
                @endif
                @if ($percent > 0 && $progress?->completed_at === null)
                    <span class="progress-track"><span style="width: {{ $percent }}%"></span></span>
                @endif
            </span>
        </a>
    @endforeach
</div>
