@extends('layouts.app')

@section('title', __('Favorites & Watch Later'))

@section('content')
    <div class="page-shell favorites-page" data-favorites-page>
        <header class="content-section-heading">
            <div class="eyebrow">{{ __('YOUR SAVED LIBRARY') }}</div>
            <h1>{{ __('Favorites & Watch Later') }}</h1>
            <p>{{ __('Movies and series you have saved for later.') }}</p>
        </header>

        <section class="content-section" aria-labelledby="favorite-movies-heading" data-favorite-section>
            <div class="section-heading">
                <h2 id="favorite-movies-heading">{{ __('Movies') }}</h2>
            </div>
            <div class="movie-grid" data-favorite-items>
                @foreach ($movies as $movie)
                    @include('favorites.partials.card', ['item' => $movie, 'type' => 'movie'])
                @endforeach
            </div>
            <p class="favorites-empty" data-favorites-empty @if ($movies->isNotEmpty()) hidden @endif>
                {{ __('No movies saved yet.') }}
            </p>
        </section>

        <section class="content-section" aria-labelledby="favorite-series-heading" data-favorite-section>
            <div class="section-heading">
                <h2 id="favorite-series-heading">{{ __('Series') }}</h2>
            </div>
            <div class="movie-grid" data-favorite-items>
                @foreach ($series as $item)
                    @include('favorites.partials.card', ['item' => $item, 'type' => 'series'])
                @endforeach
            </div>
            <p class="favorites-empty" data-favorites-empty @if ($series->isNotEmpty()) hidden @endif>
                {{ __('No series saved yet.') }}
            </p>
        </section>
    </div>
@endsection
