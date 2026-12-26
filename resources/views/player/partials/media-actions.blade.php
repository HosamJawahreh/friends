@php
    $favoriteStoreUrl = route($favoriteRoutePrefix.'.favorites.store', $favoriteModel);
    $favoriteDestroyUrl = route($favoriteRoutePrefix.'.favorites.destroy', $favoriteModel);
    $selectedSubtitleChoice = $selectedSubtitleChoice ?? 'off';
    $legacySubtitleLanguageCode = \App\Support\SubtitleLanguage::normalize($legacySubtitleLanguage ?? 'ar') ?? 'ar';
    $legacySubtitleIsOriginal = $legacySubtitleIsOriginal ?? true;
    $embeddedSubtitleStreams = $embeddedSubtitleStreams ?? [];
    $burnedInLanguage = \App\Support\SubtitleLanguage::normalize($burnedInLanguage ?? null);
    $subtitleInspectionAvailable = $subtitleInspectionAvailable ?? true;
    $hasOriginalSubtitle = ($legacySubtitleIsOriginal && $legacySubtitleUrl)
        || $embeddedSubtitleStreams !== []
        || $burnedInLanguage !== null;
@endphp

<section class="media-actions"
         aria-label="{{ __('Subtitles and media actions') }}"
         data-media-actions
         data-subtitle-search-url="{{ $subtitleSearchUrl }}"
         data-subtitle-select-url="{{ $subtitleSelectUrl }}"
         data-subtitle-preference-url="{{ route('account.subtitle-preference.update') }}"
         data-subtitle-preference-saved="{{ __('Subtitle preference saved.') }}"
         data-subtitle-preference-error="{{ __('Your subtitle preference could not be saved.') }}"
         data-video-download-url="{{ $videoDownloadUrl }}"
         data-csrf-token="{{ csrf_token() }}">
    @if (session('subtitle_download_error'))
        <p class="subtitle-download-error" role="alert">{{ session('subtitle_download_error') }}</p>
    @endif

    <div class="subtitle-selection-row" data-subtitle-selection-row>
        <label class="subtitle-selection-control" for="subtitle-options">
            <span>{{ __('Subtitles') }}</span>
            <select id="subtitle-options" data-subtitle-options>
                @if ($burnedInLanguage)
                    <option value="burned-in"
                            data-subtitle-choice="burned-in"
                            data-subtitle-preference-language="{{ $burnedInLanguage }}"
                            @selected($selectedSubtitleChoice === 'burned-in')>
                        {{ __('Original (:language — Burned-in)', ['language' => strtoupper($burnedInLanguage)]) }}
                    </option>
                @elseif ($subtitleInspectionAvailable)
                    <option value="off"
                            data-subtitle-choice="off"
                            data-subtitle-preference-language="off"
                            @selected($selectedSubtitleChoice === 'off')>
                        {{ $hasOriginalSubtitle ? __('No Subtitles') : __('Original (No Subtitle)') }}
                    </option>
                @else
                    <option value="unknown"
                            data-subtitle-choice="unknown"
                            data-subtitle-preference-language="off"
                            @selected($selectedSubtitleChoice === 'unknown')>
                        {{ __('Original (Subtitle Status Unknown)') }}
                    </option>
                @endif
                @if ($legacySubtitleUrl)
                    <option value="legacy"
                            data-subtitle-choice="legacy"
                            data-subtitle-url="{{ $legacySubtitleUrl }}"
                            data-subtitle-language="{{ $legacySubtitleLanguageCode }}"
                            data-subtitle-preference-language="{{ $legacySubtitleLanguageCode }}"
                            data-subtitle-name="{{ $subtitleLanguages[$legacySubtitleLanguageCode] ?? strtoupper($legacySubtitleLanguageCode) }}"
                            data-subtitle-label="{{ $subtitleLanguages[$legacySubtitleLanguageCode] ?? strtoupper($legacySubtitleLanguageCode) }}"
                            @selected($selectedSubtitleChoice === 'legacy')>
                        @if ($legacySubtitleIsOriginal)
                            {{ __('Original (:language)', ['language' => strtoupper($legacySubtitleLanguageCode)]) }}
                        @else
                            {{ ($subtitleLanguages[$legacySubtitleLanguageCode] ?? strtoupper($legacySubtitleLanguageCode)).' ('.strtoupper($legacySubtitleLanguageCode).')' }}
                        @endif
                    </option>
                @endif
                @foreach ($embeddedSubtitleStreams as $embeddedSubtitleStream)
                    @php
                        $embeddedLanguageCode = $embeddedSubtitleStream['language'];
                        $embeddedChoice = 'embedded-'.$embeddedSubtitleStream['index'];
                        $embeddedLanguageName = $subtitleLanguages[$embeddedLanguageCode] ?? strtoupper($embeddedLanguageCode);
                    @endphp
                    <option value="{{ $embeddedChoice }}"
                            data-subtitle-choice="{{ $embeddedChoice }}"
                            data-subtitle-url="{{ route($mediaRoutePrefix.'.embedded-subtitles.show', [$mediaModel, $embeddedSubtitleStream['index']]) }}"
                            data-subtitle-language="{{ $embeddedLanguageCode }}"
                            data-subtitle-preference-language="{{ $embeddedLanguageCode }}"
                            data-subtitle-name="{{ $embeddedLanguageName }}"
                            data-subtitle-label="{{ $embeddedLanguageName }}"
                            @selected($selectedSubtitleChoice === $embeddedChoice)>
                        {{ __('Original (:language)', ['language' => strtoupper($embeddedLanguageCode)]) }}
                    </option>
                @endforeach
                @foreach ($subtitleTracks as $subtitleTrack)
                    @php
                        $languageCode = \App\Support\SubtitleLanguage::normalize($subtitleTrack->language)
                            ?? strtolower($subtitleTrack->language);
                        $languageName = $subtitleTrack->language_name
                            ?: ($subtitleLanguages[$languageCode] ?? strtoupper($languageCode));
                        $subtitleChoice = 'track-'.$subtitleTrack->id;
                        $machineTranslated = $subtitleTrack->translation_type === 'machine_translated';
                    @endphp
                    <option value="{{ $subtitleChoice }}"
                            data-subtitle-choice="{{ $subtitleChoice }}"
                            data-subtitle-url="{{ route($mediaRoutePrefix.'.subtitle-tracks.show', [$mediaModel, $subtitleTrack]) }}"
                            data-subtitle-language="{{ $languageCode }}"
                            data-subtitle-preference-language="{{ $languageCode }}"
                            data-subtitle-name="{{ $languageName }}"
                            data-subtitle-label="{{ $subtitleTrack->label }}"
                            data-subtitle-translation-type="{{ $subtitleTrack->translation_type }}"
                            @selected($selectedSubtitleChoice === $subtitleChoice)>
                        {{ $languageName }} ({{ strtoupper($languageCode) }}){{ $machineTranslated ? ' · '.__('MACHINE TRANSLATED') : '' }}
                    </option>
                @endforeach
            </select>
        </label>
        <button class="subtitle-search-toggle"
                type="button"
                aria-expanded="false"
                aria-controls="subtitle-search-panel"
                data-subtitle-search-toggle>
            {{ __('Find Another Language') }}
        </button>
    </div>

    <div class="media-action-buttons" data-media-action-row>
        <a class="media-action-button media-action-button--download"
           href="{{ $videoDownloadUrl }}?subtitle={{ rawurlencode($selectedSubtitleChoice) }}"
           data-subtitle-download>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 16v4h14v-4"/></svg>
            {{ __('Download') }}
        </a>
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
            <button class="media-action-button favorite-toggle-button{{ $isFavorited ? ' is-favorited' : '' }}"
                    type="submit"
                    aria-label="{{ $isFavorited ? __('Remove from favorites') : __('Add to favorites') }}"
                    title="{{ $isFavorited ? __('Remove from favorites') : __('Add to favorites') }}"
                    aria-pressed="{{ $isFavorited ? 'true' : 'false' }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20.8 8.7c0 5.2-8.8 10-8.8 10s-8.8-4.8-8.8-10A4.7 4.7 0 0 1 12 6.3a4.7 4.7 0 0 1 8.8 2.4Z"/></svg>
                <span>{{ __('Favourite') }}</span>
            </button>
            <span class="sr-only" data-favorite-status role="status" aria-live="polite"></span>
        </form>
    </div>

    <div class="subtitle-search-panel" id="subtitle-search-panel" data-subtitle-search-panel hidden>
        <form class="subtitle-search-form" data-subtitle-search-form>
            <label for="subtitle-language">{{ __('Subtitle language') }}</label>
            <select id="subtitle-language" name="language" required>
                <option value="" selected disabled>{{ __('Choose a language') }}</option>
                @foreach ($subtitleLanguages as $code => $label)
                    <option value="{{ $code }}">{{ $label }}</option>
                @endforeach
            </select>
            <button class="subtitle-search-submit" type="submit">{{ __('Search') }}</button>
        </form>
        <span class="subtitle-search-spinner" data-subtitle-search-spinner aria-hidden="true" hidden></span>
        <p class="subtitle-search-feedback" data-subtitle-search-feedback role="status" aria-live="polite" hidden></p>
        <div class="subtitle-search-results" data-subtitle-search-results></div>
    </div>
</section>
