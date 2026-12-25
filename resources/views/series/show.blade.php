@extends('layouts.app')

@section('title', $series->title)

@section('content')
    <div class="page-shell series-page">
        <a class="back-link" href="{{ route('home', ['type' => 'series']) }}"><span aria-hidden="true">←</span> All series</a>

        <section class="series-hero series-hero--compact" aria-labelledby="series-title">
            <div class="series-hero-copy">
                <h1 id="series-title">{{ $series->title }}</h1>
                @if ($series->description)
                    <p>{{ $series->description }}</p>
                @endif
            </div>
        </section>

        <section class="content-section series-seasons" aria-labelledby="series-seasons-heading">
            <div class="section-heading">
                <div>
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
