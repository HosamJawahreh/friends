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
                <form class="series-favorite-toggle"
                      method="POST"
                      action="{{ $isFavorited ? route('series.favorites.destroy', $series) : route('series.favorites.store', $series) }}"
                      data-favorite-form
                      data-add-url="{{ route('series.favorites.store', $series) }}"
                      data-remove-url="{{ route('series.favorites.destroy', $series) }}"
                      data-add-label="{{ __('Add to favorites') }}"
                      data-remove-label="{{ __('Remove from favorites') }}">
                    @csrf
                    <input type="hidden" name="_method" value="{{ $isFavorited ? 'DELETE' : 'PUT' }}">
                    <button class="favorite-toggle-button{{ $isFavorited ? ' is-favorited' : '' }}"
                            type="submit"
                            aria-label="{{ $isFavorited ? __('Remove from favorites') : __('Add to favorites') }}"
                            title="{{ $isFavorited ? __('Remove from favorites') : __('Add to favorites') }}"
                            aria-pressed="{{ $isFavorited ? 'true' : 'false' }}">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.8 8.7c0 5.2-8.8 10-8.8 10s-8.8-4.8-8.8-10A4.7 4.7 0 0 1 12 6.3a4.7 4.7 0 0 1 8.8 2.4Z"/></svg>
                    </button>
                    <span class="sr-only" data-favorite-status role="status" aria-live="polite"></span>
                </form>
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
