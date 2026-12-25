@extends('layouts.app')

@section('title', $series->title)

@section('content')
    <div class="page-shell series-page">
        <a class="back-link" href="{{ route('friends-library.index', ['type' => 'series']) }}"><span aria-hidden="true">←</span> All series</a>

        <section class="series-hero">
            <img class="series-hero-art" src="{{ route('series.poster', $series) }}" alt="" fetchpriority="high">
            <div class="series-hero-copy">
                <div class="eyebrow"><span class="eyebrow-dot"></span> YOUR PRIVATE SERIES LIBRARY</div>
                <h1>{{ $series->title }}</h1>
                @if ($series->description)
                    <p>{{ $series->description }}</p>
                @endif
                <span class="series-hero-count">
                    {{ $seasonCounts->count() }} {{ $seasonCounts->count() === 1 ? 'season' : 'seasons' }}
                    <i aria-hidden="true">·</i>
                    {{ $totalEpisodes }} {{ $totalEpisodes === 1 ? 'episode' : 'episodes' }}
                </span>
            </div>
        </section>

        <section class="content-section series-seasons" aria-labelledby="series-seasons-heading">
            <div class="section-heading">
                <div>
                    <div class="eyebrow">CHOOSE WHERE TO BEGIN</div>
                    <h2 id="series-seasons-heading">Seasons</h2>
                </div>
            </div>

            @if ($seasonCounts->isNotEmpty())
                @include('series.partials.season-grid', [
                    'series' => $series,
                    'seasonCounts' => $seasonCounts,
                    'showSeriesPoster' => true,
                ])
            @else
                <div class="empty-state">
                    <span class="empty-icon" aria-hidden="true">▶</span>
                    <h3>Episodes will appear here when they are added.</h3>
                    <p>This series is ready for its first season.</p>
                </div>
            @endif
        </section>
    </div>
@endsection
