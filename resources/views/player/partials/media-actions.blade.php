@php
    $favoriteStoreUrl = route($favoriteRoutePrefix.'.favorites.store', $favoriteModel);
    $favoriteDestroyUrl = route($favoriteRoutePrefix.'.favorites.destroy', $favoriteModel);
    $selectedSubtitleChoice = $legacySubtitleUrl
        ? 'legacy'
        : ($selectedSubtitleTrack ? 'track-'.$selectedSubtitleTrack->id : 'off');
    $legacySubtitleLanguageCode = strtolower($legacySubtitleLanguage ?: 'en');
    $legacySubtitleLanguageName = $subtitleLanguages[$legacySubtitleLanguageCode]
        ?? strtoupper($legacySubtitleLanguageCode);
    $legacySubtitleFormat = $legacySubtitleUrl
        ? strtoupper(pathinfo($mediaModel->subtitle_path, PATHINFO_EXTENSION))
        : '';
    $subtitleSummaryNames = [];
    if ($legacySubtitleUrl) {
        $subtitleSummaryNames[] = 'Original ('.strtoupper($legacySubtitleLanguageCode).')';
    }
    foreach ($subtitleTracks as $subtitleTrack) {
        $languageCode = strtolower($subtitleTrack->language);
        $languageName = $subtitleTrack->language_name
            ?: ($subtitleLanguages[$languageCode] ?? strtoupper($languageCode));
        $subtitleSummaryNames[] = $languageName.' ('.strtoupper($languageCode).')';
    }
@endphp

<section class="media-actions"
         aria-label="{{ __('Subtitles and versions') }}"
         data-media-actions
         data-subtitle-mode="play"
         data-subtitle-search-url="{{ $subtitleSearchUrl }}"
         data-subtitle-select-url="{{ $subtitleSelectUrl }}"
         data-csrf-token="{{ csrf_token() }}">
    <header class="subtitle-selector-header">
        <span class="subtitle-selector-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24"><rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M6 10h5m-5 4h3m4-4h5m-5 4h3"/></svg>
        </span>
        <div class="subtitle-selector-heading">
            <h2>{{ __('Subtitles & Versions') }}</h2>
            <p>{{ __('Choose how to watch or download') }}</p>
        </div>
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
    </header>

    <div class="subtitle-mode-tabs" role="tablist" aria-label="{{ __('Subtitle actions') }}">
        <button id="subtitle-play-tab"
                class="subtitle-mode-tab is-active"
                type="button"
                role="tab"
                aria-selected="true"
                aria-controls="subtitle-play-panel"
                tabindex="0"
                data-subtitle-mode-tab="play">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5.5v13l10-6.5z"/></svg>
            {{ __('Play Options') }}
        </button>
        <button id="subtitle-download-tab"
                class="subtitle-mode-tab"
                type="button"
                role="tab"
                aria-selected="false"
                aria-controls="subtitle-download-panel"
                tabindex="-1"
                data-subtitle-mode-tab="download">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 16v4h14v-4"/></svg>
            {{ __('Download Options') }}
        </button>
    </div>

    <section class="subtitle-versions-card" aria-labelledby="subtitle-versions-title">
        <h3 id="subtitle-versions-title">{{ __('Available Versions') }}</h3>
        <div class="subtitle-version-list" role="group" aria-label="{{ __('Available subtitle versions') }}" data-subtitle-options>
            <button class="subtitle-version-choice subtitle-choice subtitle-choice--none"
                    type="button"
                    data-subtitle-choice="off"
                    data-subtitle-name="{{ __('Without Subtitle') }}"
                    data-subtitle-kind="none"
                    aria-pressed="{{ $selectedSubtitleChoice === 'off' ? 'true' : 'false' }}">
                <span class="subtitle-version-code subtitle-version-code--none" aria-hidden="true">CC</span>
                <span class="subtitle-version-copy">
                    <strong>{{ __('Without Subtitle') }}</strong>
                    <small>{{ __('Clean original video') }}</small>
                </span>
                <span class="subtitle-version-status">{{ __('Always available') }}</span>
            </button>

            @if ($legacySubtitleUrl)
                <button class="subtitle-version-choice subtitle-choice"
                        type="button"
                        data-subtitle-choice="legacy"
                        data-subtitle-url="{{ $legacySubtitleUrl }}"
                        data-subtitle-download-url="{{ $legacySubtitleDownloadUrl }}"
                        data-subtitle-language="{{ $legacySubtitleLanguageCode }}"
                        data-subtitle-name="{{ $legacySubtitleLanguageName }}"
                        data-subtitle-format="{{ $legacySubtitleFormat }}"
                        data-subtitle-label="{{ $legacySubtitleLanguageName }}"
                        data-subtitle-kind="original"
                        aria-pressed="{{ $selectedSubtitleChoice === 'legacy' ? 'true' : 'false' }}">
                    <span class="subtitle-version-code" aria-hidden="true">{{ strtoupper($legacySubtitleLanguageCode) }}</span>
                    <span class="subtitle-version-copy">
                        <strong>{{ __('Original (:language)', ['language' => $legacySubtitleLanguageName]) }}</strong>
                        <small>{{ __('Built-in subtitle') }}{{ $legacySubtitleFormat ? ' · '.$legacySubtitleFormat : '' }}</small>
                    </span>
                    <span class="subtitle-version-status">{{ __('Original') }}</span>
                </button>
            @endif

            <div class="subtitle-additional-list" data-additional-subtitle-list>
                <h4 class="subtitle-additional-heading">{{ __('Additional Subtitles') }}</h4>
                @foreach ($subtitleTracks as $subtitleTrack)
                    @php
                        $languageCode = strtolower($subtitleTrack->language);
                        $languageName = $subtitleTrack->language_name
                            ?: ($subtitleLanguages[$languageCode] ?? strtoupper($languageCode));
                        $subtitleFormat = strtoupper($subtitleTrack->subtitle_format ?: pathinfo($subtitleTrack->disk_path, PATHINFO_EXTENSION));
                        $subtitleMetadata = collect([
                            $subtitleTrack->release_name,
                            $subtitleTrack->provider,
                            $subtitleTrack->uploader,
                        ])->filter()->implode(' · ');
                        $subtitleChoice = 'track-'.$subtitleTrack->id;
                    @endphp
                    <button class="subtitle-version-choice subtitle-choice"
                            type="button"
                            data-subtitle-choice="{{ $subtitleChoice }}"
                            data-subtitle-url="{{ route($mediaRoutePrefix.'.subtitle-tracks.show', [$mediaModel, $subtitleTrack]) }}"
                            data-subtitle-download-url="{{ route($mediaRoutePrefix.'.subtitle-tracks.download', [$mediaModel, $subtitleTrack]) }}"
                            data-subtitle-language="{{ $languageCode }}"
                            data-subtitle-name="{{ $languageName }}"
                            data-subtitle-format="{{ $subtitleFormat }}"
                            data-subtitle-label="{{ $subtitleTrack->label }}"
                            data-subtitle-release="{{ $subtitleTrack->release_name }}"
                            data-subtitle-uploader="{{ $subtitleTrack->uploader }}"
                            data-subtitle-kind="additional"
                            aria-pressed="{{ $selectedSubtitleChoice === $subtitleChoice ? 'true' : 'false' }}">
                        <span class="subtitle-version-code" aria-hidden="true">{{ strtoupper($languageCode) }}</span>
                        <span class="subtitle-version-copy">
                            <strong>{{ $languageName }}</strong>
                            <small>{{ __('Additional') }} · {{ $subtitleFormat }} · {{ __('Validated') }}</small>
                            @if ($subtitleMetadata !== '')
                                <small class="subtitle-version-release">{{ $subtitleMetadata }}</small>
                            @endif
                        </span>
                        <span class="subtitle-version-status">{{ __('Validated') }}</span>
                    </button>
                @endforeach
            </div>

            <button class="subtitle-search-toggle"
                    type="button"
                    aria-expanded="false"
                    aria-controls="subtitle-search-panel"
                    data-subtitle-search-toggle>
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/></svg>
                {{ __('Find another subtitle language') }}
            </button>
        </div>

        <div class="subtitle-version-summary" data-subtitle-version-summary aria-live="polite">
            <span class="subtitle-summary-check" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="m6 12 4 4 8-9"/></svg>
            </span>
            <strong data-subtitle-count>{{ trans_choice(':count subtitle available|:count subtitles available', count($subtitleSummaryNames), ['count' => count($subtitleSummaryNames)]) }}</strong>
            <span class="subtitle-summary-divider" aria-hidden="true"></span>
            <span data-subtitle-language-summary>{{ implode(', ', $subtitleSummaryNames) }}</span>
        </div>
    </section>

    <section id="subtitle-play-panel"
             class="subtitle-action-panel"
             role="tabpanel"
             aria-labelledby="subtitle-play-tab"
             data-subtitle-mode-panel="play">
        <div class="subtitle-action-copy">
            <strong>{{ __('Play with the selected subtitles') }}</strong>
            <span>{{ __('Switching subtitle tracks keeps your current video and playback position.') }}</span>
        </div>
        <button class="subtitle-primary-action"
                type="button"
                data-subtitle-play>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5.5v13l10-6.5z"/></svg>
            {{ __('Play selected version') }}
        </button>
    </section>

    <section id="subtitle-download-panel"
             class="subtitle-action-panel subtitle-download-options"
             role="tabpanel"
             aria-labelledby="subtitle-download-tab"
             data-subtitle-mode-panel="download"
             hidden>
        <div class="subtitle-download-item">
            <div class="subtitle-action-copy">
                <strong>{{ __('Original video') }}</strong>
                <span>{{ __('One unchanged video file is shared by every subtitle choice.') }}</span>
            </div>
            <a class="subtitle-primary-action"
               href="{{ $videoDownloadUrl }}"
               aria-label="{{ __('Download original video') }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 16v4h14v-4"/></svg>
                {{ __('Download video') }}
            </a>
        </div>
        <div class="subtitle-download-item">
            <div class="subtitle-action-copy">
                <strong>{{ __('Subtitle sidecar') }}</strong>
                <span data-subtitle-download-description>{{ __('Download the selected subtitle separately; the video will not be changed.') }}</span>
            </div>
            <a class="subtitle-primary-action"
               href="#"
               data-selected-subtitle-download
               aria-label="{{ __('Download selected subtitle') }}"
               hidden>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4M5 16v4h14v-4"/></svg>
                {{ __('Download subtitle') }}
            </a>
        </div>
    </section>

    <div class="subtitle-search-panel" id="subtitle-search-panel" data-subtitle-search-panel hidden>
        <form class="subtitle-search-form" data-subtitle-search-form>
            <label for="subtitle-language">{{ __('Find subtitle language') }}</label>
            <select id="subtitle-language" name="language">
                <option value="all">{{ __('All languages') }}</option>
                @foreach ($subtitleLanguages as $code => $label)
                    <option value="{{ $code }}">{{ $label }}</option>
                @endforeach
            </select>
            <button class="subtitle-search-submit" type="submit">{{ __('Search providers') }}</button>
        </form>
        <span class="subtitle-search-spinner" data-subtitle-search-spinner aria-hidden="true" hidden></span>
        <p class="subtitle-search-feedback" data-subtitle-search-feedback role="status" aria-live="polite" hidden></p>
        <div class="subtitle-search-results" data-subtitle-search-results></div>
    </div>
</section>
