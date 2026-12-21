<div class="season-grid">
    @for ($season = 1; $season <= 10; $season++)
        @php
            $isActiveSeason = isset($activeSeason) && (int) $activeSeason === $season;
            $episodeCount = $seasonCounts[$season] ?? 0;
        @endphp
        <a class="season-card{{ $isActiveSeason ? ' is-active' : '' }}"
           href="{{ route('seasons.show', $season) }}"
           aria-label="{{ $isActiveSeason ? 'Current Season' : 'Browse Season' }} {{ $season }}, {{ $episodeCount }} available episodes"
           @if ($isActiveSeason) aria-current="page" @endif>
            <span class="season-card-art">
                <img src="{{ asset('images/seasons/season-'.str_pad((string) $season, 2, '0', STR_PAD_LEFT).'.jpg') }}" alt="" loading="lazy">
                <span class="season-card-label" aria-hidden="true">
                    <span>Season</span>
                    <strong>{{ str_pad((string) $season, 2, '0', STR_PAD_LEFT) }}</strong>
                </span>
            </span>
        </a>
    @endfor
</div>
