<div class="series-season-grid">
    @foreach ($seasonCounts as $seasonNumber => $episodeCount)
        @php
            $isActiveSeason = isset($activeSeason) && (int) $activeSeason === (int) $seasonNumber;
        @endphp
        <a class="series-season-card{{ $isActiveSeason ? ' is-active' : '' }}"
           href="{{ route('series.seasons.show', ['series' => $series, 'season' => $seasonNumber]) }}"
           aria-label="{{ $isActiveSeason ? 'Current Season' : 'Browse Season' }} {{ $seasonNumber }}, {{ $episodeCount }} available episodes"
           @if ($isActiveSeason) aria-current="page" @endif>
            <span class="series-season-card-art{{ ($showSeriesPoster ?? false) ? ' has-poster' : '' }}">
                @if ($showSeriesPoster ?? false)
                    <img class="series-season-card-poster" src="{{ route('series.poster', $series) }}" alt="" loading="lazy">
                    <span class="series-season-card-shade" aria-hidden="true"></span>
                @endif
                <span class="eyebrow">SEASON</span>
                <strong>{{ str_pad((string) $seasonNumber, 2, '0', STR_PAD_LEFT) }}</strong>
                <small>{{ $episodeCount }} {{ $episodeCount === 1 ? 'episode' : 'episodes' }}</small>
            </span>
        </a>
    @endforeach
</div>
