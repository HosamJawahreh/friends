<div class="season-grid">
    @for ($season = 1; $season <= 10; $season++)
        <a class="season-card" href="{{ route('seasons.show', $season) }}" aria-label="Browse Season {{ $season }}, {{ $seasonCounts[$season] ?? 0 }} available episodes">
            <span class="season-card-art">
                <img src="{{ asset('images/seasons/season-'.str_pad((string) $season, 2, '0', STR_PAD_LEFT).'.jpg') }}" alt="" loading="lazy">
                <span class="season-card-label" aria-hidden="true">
                    <span>SEASON</span>
                    <strong>{{ $season }}</strong>
                </span>
            </span>
        </a>
    @endfor
</div>
