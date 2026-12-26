@php
    $isMovie = $item->media_type === 'movie';
    $progress = $item->progress;
    $position = (float) ($progress?->position_seconds ?? 0);
    $canResume = $progress !== null && $progress->completed_at === null && $position > 0;
    $href = $isMovie
        ? route('movies.show', $item->id)
        : ($item->resume_episode
            ? route('episodes.show', $item->resume_episode)
            : route('series.show', $item->slug));
    $posterUrl = $isMovie
        ? route('movies.poster', ['movie' => $item->id, 'library' => 1])
        : route('series.poster', $item->slug);
    $favoriteRoutePrefix = $isMovie ? 'movies' : 'series';
    $favoriteTarget = $isMovie ? $item->id : $item->slug;
    $isFavorited = (bool) $item->is_favorited;
    $favoriteStoreUrl = route($favoriteRoutePrefix.'.favorites.store', $favoriteTarget);
    $favoriteDestroyUrl = route($favoriteRoutePrefix.'.favorites.destroy', $favoriteTarget);
@endphp

<article class="movie-card library-media-card">
    <a class="library-media-card-link" href="{{ $href }}" aria-label="{{ $canResume ? 'Resume' : 'Open' }} {{ $item->title }}">
        <span class="movie-card-art{{ $isMovie ? ' movie-media-art' : ' series-media-art' }}">
            <img src="{{ $posterUrl }}" alt="" loading="lazy">
        </span>
        <span class="movie-card-meta">
            <strong>{{ $item->title }}</strong>
        </span>
    </a>
    <form class="favorite-toggle-form"
          method="POST"
          action="{{ $isFavorited ? $favoriteDestroyUrl : $favoriteStoreUrl }}"
          data-favorite-form
          data-add-url="{{ $favoriteStoreUrl }}"
          data-remove-url="{{ $favoriteDestroyUrl }}"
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
</article>
