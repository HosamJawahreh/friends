@php
    $isMovie = $type === 'movie';
    $favoriteRoutePrefix = $isMovie ? 'movies' : 'series';
    $favoriteStoreUrl = route($favoriteRoutePrefix.'.favorites.store', $item);
    $favoriteDestroyUrl = route($favoriteRoutePrefix.'.favorites.destroy', $item);
    $posterUrl = $isMovie
        ? route('movies.poster', ['movie' => $item, 'library' => 1])
        : route('series.poster', $item);
    $href = $isMovie ? route('movies.show', $item) : route('series.show', $item);
@endphp

<article class="movie-card library-media-card favorite-card">
    <a class="library-media-card-link" href="{{ $href }}" aria-label="{{ __('Open') }} {{ $item->title }}">
        <span class="movie-card-art{{ $isMovie ? ' movie-media-art' : ' series-media-art' }}">
            <img src="{{ $posterUrl }}" alt="" loading="lazy">
        </span>
        <span class="movie-card-meta">
            <strong>{{ $item->title }}</strong>
        </span>
    </a>
    <form class="favorite-toggle-form"
          method="POST"
          action="{{ $favoriteDestroyUrl }}"
          data-favorite-form
          data-add-url="{{ $favoriteStoreUrl }}"
          data-remove-url="{{ $favoriteDestroyUrl }}"
          data-add-label="{{ __('Add to favorites') }}"
          data-remove-label="{{ __('Remove from favorites') }}">
        @csrf
        <input type="hidden" name="_method" value="DELETE">
        <button class="favorite-toggle-button is-favorited"
                type="submit"
                aria-label="{{ __('Remove from favorites') }}"
                title="{{ __('Remove from favorites') }}"
                aria-pressed="true">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.8 8.7c0 5.2-8.8 10-8.8 10s-8.8-4.8-8.8-10A4.7 4.7 0 0 1 12 6.3a4.7 4.7 0 0 1 8.8 2.4Z"/></svg>
        </button>
        <span class="sr-only" data-favorite-status role="status" aria-live="polite"></span>
    </form>
</article>
