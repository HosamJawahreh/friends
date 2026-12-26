@php
    $favoriteStoreUrl = route($favoriteRoutePrefix.'.favorites.store', $favoriteModel);
    $favoriteDestroyUrl = route($favoriteRoutePrefix.'.favorites.destroy', $favoriteModel);
    $subtitleOptions = $subtitleTracks;
    $legacySubtitleLabel = $legacySubtitleLanguage === 'ar'
        ? 'Arabic'
        : strtoupper($legacySubtitleLanguage ?: 'Subtitle');
@endphp

<section class="media-actions"
         aria-label="{{ __('Media actions') }}"
         data-media-actions
         data-subtitle-search-url="{{ $subtitleSearchUrl }}"
         data-subtitle-select-url="{{ $subtitleSelectUrl }}"
         data-csrf-token="{{ csrf_token() }}">
    <form class="favorite-toggle-form favorite-toggle-form--player"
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

    <div class="subtitle-track-options" role="group" aria-label="{{ __('Subtitle tracks') }}" data-subtitle-options>
        <button class="subtitle-choice"
                type="button"
                data-subtitle-choice="off"
                aria-pressed="{{ $legacySubtitleUrl ? 'false' : 'true' }}">
            {{ __('No subtitles') }}
        </button>
        @if ($legacySubtitleUrl)
            <button class="subtitle-choice"
                    type="button"
                    data-subtitle-choice="legacy"
                    data-subtitle-url="{{ $legacySubtitleUrl }}"
                    data-subtitle-download-url="{{ $legacySubtitleDownloadUrl }}"
                    data-subtitle-language="{{ $legacySubtitleLanguage ?: 'en' }}"
                    data-subtitle-label="{{ $legacySubtitleLabel }}"
                    aria-pressed="true">
                {{ $legacySubtitleLabel }}
            </button>
        @endif
        @foreach ($subtitleOptions as $subtitleTrack)
            <button class="subtitle-choice"
                    type="button"
                    data-subtitle-choice="track-{{ $subtitleTrack->id }}"
                    data-subtitle-url="{{ route($mediaRoutePrefix.'.subtitle-tracks.show', [$mediaModel, $subtitleTrack]) }}"
                    data-subtitle-download-url="{{ route($mediaRoutePrefix.'.subtitle-tracks.download', [$mediaModel, $subtitleTrack]) }}"
                    data-subtitle-language="{{ $subtitleTrack->language }}"
                    data-subtitle-label="{{ $subtitleTrack->label }}"
                    aria-pressed="false">
                {{ $subtitleTrack->label }}
            </button>
        @endforeach
    </div>

    <button class="subtitle-search-toggle"
            type="button"
            aria-expanded="false"
            aria-controls="subtitle-search-panel"
            data-subtitle-search-toggle>
        {{ __('Find another subtitle language') }}
    </button>

    <div class="media-download-links">
        <a class="media-download-link"
           href="{{ $videoDownloadUrl }}"
           aria-label="{{ __('Download video') }}"
           title="{{ __('Download video') }}">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 16v4h14v-4"/></svg>
        </a>
        <a class="media-download-link"
           href="{{ $legacySubtitleUrl ? $legacySubtitleDownloadUrl : '#' }}"
           data-subtitle-download
           aria-label="{{ __('Download subtitle') }}"
           title="{{ __('Download subtitle') }}"
           @if (! $legacySubtitleUrl) hidden @endif>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 16v4h14v-4"/></svg>
        </a>
    </div>

    <div class="subtitle-search-panel" id="subtitle-search-panel" data-subtitle-search-panel hidden>
        <form class="subtitle-search-form" data-subtitle-search-form>
            <label for="subtitle-language">{{ __('Subtitle language') }}</label>
            <select id="subtitle-language" name="language">
                <option value="all">{{ __('All languages') }}</option>
                @foreach ($subtitleLanguages as $code => $label)
                    <option value="{{ $code }}">{{ $label }}</option>
                @endforeach
            </select>
            <button class="subtitle-search-submit" type="submit">{{ __('Search subtitles') }}</button>
        </form>
        <span class="subtitle-search-spinner" data-subtitle-search-spinner aria-hidden="true" hidden></span>
        <p class="subtitle-search-feedback" data-subtitle-search-feedback role="status" aria-live="polite" hidden></p>
        <div class="subtitle-search-results" data-subtitle-search-results></div>
    </div>
</section>
