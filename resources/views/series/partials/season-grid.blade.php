<div class="series-season-grid">
    @foreach ($seasonCounts as $seasonNumber => $episodeCount)
        <a class="series-season-card" href="{{ route('series.seasons.show', ['series' => $series, 'season' => $seasonNumber]) }}">
            <span class="series-season-card-art">
                <span class="eyebrow">SEASON</span>
                <strong>{{ str_pad((string) $seasonNumber, 2, '0', STR_PAD_LEFT) }}</strong>
                <small>{{ $episodeCount }} {{ $episodeCount === 1 ? 'episode' : 'episodes' }}</small>
            </span>
        </a>
    @endforeach
</div>
