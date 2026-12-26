if (/FriendsTVSmartScreen/i.test(navigator.userAgent)) {
    document.documentElement.classList.add('smart-screen-mode');

    const navigationKeys = new Set(['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight']);
    const focusableSelector = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])';

    document.addEventListener('keydown', (event) => {
        if (
            !navigationKeys.has(event.key)
            || event.altKey
            || event.ctrlKey
            || event.metaKey
            || event.target.closest?.('input, select, textarea, [contenteditable="true"], [role="tablist"], [data-studio-tab]')
        ) {
            return;
        }

        const activeElement = document.activeElement;
        const visibleTargets = [...document.querySelectorAll(focusableSelector)].filter((element) => (
            element !== activeElement
            && element.getClientRects().length > 0
            && getComputedStyle(element).visibility !== 'hidden'
            && !element.matches('.player-tap-zone')
            && !element.closest('.video-frame.controls-hidden .player-controls-overlay')
            && !element.closest('[hidden], [inert]')
        ));

        if (activeElement === document.body || activeElement === document.documentElement) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowRight') {
                visibleTargets.sort((first, second) => {
                    const firstRect = first.getBoundingClientRect();
                    const secondRect = second.getBoundingClientRect();

                    return firstRect.top - secondRect.top || firstRect.left - secondRect.left;
                });
                visibleTargets[0]?.focus({ preventScroll: true });
                visibleTargets[0]?.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'nearest' });
                if (visibleTargets[0]) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                }
            }

            return;
        }

        const currentRect = activeElement.getBoundingClientRect();
        const horizontal = event.key === 'ArrowLeft' || event.key === 'ArrowRight';
        const direction = event.key === 'ArrowRight' || event.key === 'ArrowDown' ? 1 : -1;
        let nearestTarget = null;
        let nearestScore = Number.POSITIVE_INFINITY;

        for (const target of visibleTargets) {
            const targetRect = target.getBoundingClientRect();
            const horizontalDistance = targetRect.left + targetRect.width / 2 - (currentRect.left + currentRect.width / 2);
            const verticalDistance = targetRect.top + targetRect.height / 2 - (currentRect.top + currentRect.height / 2);
            const primaryDistance = horizontal ? horizontalDistance * direction : verticalDistance * direction;

            if (primaryDistance <= 1) {
                continue;
            }

            const crossDistance = horizontal ? Math.abs(verticalDistance) : Math.abs(horizontalDistance);
            const score = primaryDistance + crossDistance * 1.75;

            if (score < nearestScore) {
                nearestScore = score;
                nearestTarget = target;
            }
        }

        if (nearestTarget) {
            event.preventDefault();
            event.stopImmediatePropagation();
            nearestTarget.focus({ preventScroll: true });
            nearestTarget.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'nearest' });
        }
    }, true);
}

document.addEventListener('submit', async (event) => {
    const form = event.target instanceof Element
        ? event.target.closest('form[data-favorite-form]')
        : null;
    if (!form) {
        return;
    }

    const button = form.querySelector('button[type="submit"]');
    const status = form.querySelector('[data-favorite-status]');
    const methodField = form.querySelector('input[name="_method"]');
    if (!button || !methodField) {
        return;
    }

    event.preventDefault();
    button.disabled = true;
    if (status) {
        status.textContent = '';
    }

    try {
        const response = await fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
        const payload = await response.json();
        if (!response.ok || typeof payload.favorited !== 'boolean') {
            throw new Error(payload.message || `Favorite update failed with HTTP ${response.status}.`);
        }

        const favorited = payload.favorited;
        form.action = favorited ? form.dataset.removeUrl : form.dataset.addUrl;
        methodField.value = favorited ? 'DELETE' : 'PUT';
        button.setAttribute('aria-pressed', String(favorited));
        button.setAttribute('aria-label', favorited ? form.dataset.removeLabel : form.dataset.addLabel);
        button.title = favorited ? form.dataset.removeLabel : form.dataset.addLabel;
        button.classList.toggle('is-favorited', favorited);
        if (status) {
            status.textContent = payload.message;
        }

        if (!favorited && form.closest('[data-favorites-page]')) {
            const card = form.closest('.favorite-card');
            const section = form.closest('[data-favorite-section]');
            card?.setAttribute('hidden', '');
            const remainingCards = section?.querySelectorAll('.favorite-card:not([hidden])').length ?? 1;
            const emptyMessage = section?.querySelector('[data-favorites-empty]');
            if (emptyMessage && remainingCards === 0) {
                emptyMessage.hidden = false;
            }
        }
    } catch (error) {
        console.error(error);
        if (status) {
            status.textContent = 'Could not update favorites. Please try again.';
        }
    } finally {
        button.disabled = false;
    }
});

const playerPage = document.querySelector('.player-page');
const video = document.querySelector('#episode-player');

if (playerPage && video) {
    const frame = document.querySelector('#video-frame');
    const usesFilmohubSubtitleStyle = frame?.dataset.subtitleStyle === 'filmohub';
    const loading = document.querySelector('#video-loading');
    const status = document.querySelector('#progress-status');
    const speed = document.querySelector('#playback-speed');
    const seek = document.querySelector('#video-seek');
    const currentTimeLabel = document.querySelector('#current-time');
    const durationLabel = document.querySelector('#duration-time');
    const volume = document.querySelector('#volume-level');
    const muteToggle = document.querySelector('#mute-toggle');
    const brightnessControl = document.querySelector('#brightness-control');
    const brightnessToggle = document.querySelector('#brightness-toggle');
    const brightnessPopover = document.querySelector('#brightness-popover');
    const brightnessSlider = document.querySelector('#brightness-level');
    const brightnessValue = document.querySelector('#brightness-value');
    const adjustmentFeedback = frame ? document.createElement('div') : null;
    const mobileGestureHint = frame ? document.createElement('div') : null;
    const adjustmentLabel = document.createElement('span');
    const adjustmentValue = document.createElement('strong');
    const adjustmentMeter = document.createElement('span');
    const adjustmentMeterFill = document.createElement('span');
    const mediaActions = document.querySelector('[data-media-actions]');
    const subtitleOptions = document.querySelector('[data-subtitle-options]');
    const subtitleDownload = document.querySelector('[data-subtitle-download]');
    let subtitlePreferenceSave = Promise.resolve();
    const subtitleSearchToggle = document.querySelector('[data-subtitle-search-toggle]');
    const subtitleSearchPanel = document.querySelector('[data-subtitle-search-panel]');
    const subtitleSearchForm = document.querySelector('[data-subtitle-search-form]');
    const subtitleSearchSpinner = document.querySelector('[data-subtitle-search-spinner]');
    const subtitleSearchFeedback = document.querySelector('[data-subtitle-search-feedback]');
    const subtitleSearchResults = document.querySelector('[data-subtitle-search-results]');
    const fullscreenToggle = document.querySelector('#fullscreen-toggle');
    const pipToggle = document.querySelector('#pip-toggle');
    const skipFeedback = document.querySelector('#skip-feedback');
    const resumeAt = Number(playerPage.dataset.resume || 0);
    const mediaKind = playerPage.dataset.mediaKind || 'episode';
    const mediaLabel = mediaKind === 'movie' ? 'movie' : 'episode';
    const loadingMessage = loading?.querySelector('.video-loading-message');
    const nextUrl = playerPage.dataset.nextUrl;
    let lastSavedAt = -1;
    let saving = null;
    let hideControlsTimer;
    let skipFeedbackTimer;
    let adjustmentFeedbackTimer;
    let mobileGestureHintTimer;
    let skipNextTapZoneClick = false;
    let swipeStart = null;
    let adjustmentGesture = null;
    let longPressTimer;
    let previousPlaybackRate = video.playbackRate;
    adjustmentFeedback?.classList.add('player-adjustment-feedback');
    adjustmentFeedback?.setAttribute('aria-hidden', 'true');
    adjustmentLabel.className = 'player-adjustment-label';
    adjustmentValue.className = 'player-adjustment-value';
    adjustmentMeter.className = 'player-adjustment-meter';
    adjustmentMeterFill.className = 'player-adjustment-meter-fill';
    adjustmentMeter.append(adjustmentMeterFill);
    adjustmentFeedback?.append(adjustmentLabel, adjustmentValue, adjustmentMeter);
    mobileGestureHint?.classList.add('player-mobile-gesture-hint');
    mobileGestureHint?.setAttribute('aria-hidden', 'true');
    if (mobileGestureHint) {
        mobileGestureHint.textContent = 'Swipe up/down · Left: brightness · Right: volume';
    }
    frame?.append(adjustmentFeedback, mobileGestureHint);
    const isMobileFullscreenTouch = () => Boolean(
        frame
        && (document.fullscreenElement === frame || document.webkitFullscreenElement === frame)
        && window.matchMedia('(pointer: coarse)').matches,
    );
    const initiallySelectedSubtitle = subtitleOptions?.selectedOptions?.[0];
    let activeSubtitleChoice = initiallySelectedSubtitle?.dataset.subtitleChoice || 'off';
    let selectedSubtitleChoice = activeSubtitleChoice;
    let captionsEnabled = !['off', 'burned-in', 'unknown'].includes(activeSubtitleChoice);
    const adjustedSubtitleCues = new WeakSet();
    const filmohubSubtitleAdvanceSeconds = 1.45;

    const showLoading = (label) => {
        if (!loading) {
            return;
        }

        loading.hidden = false;
        loading.classList.remove('has-message');
        loading.setAttribute('aria-label', label);
        frame?.classList.add('is-loading');

        if (loadingMessage) {
            loadingMessage.textContent = '';
            loadingMessage.hidden = true;
        }
    };

    const showLoadingMessage = (message) => {
        if (!loading) {
            return;
        }

        loading.hidden = false;
        loading.classList.add('has-message');
        loading.setAttribute('aria-label', message);
        frame?.classList.add('is-loading');

        if (loadingMessage) {
            loadingMessage.textContent = message;
            loadingMessage.hidden = false;
        }
    };

    const hideLoading = () => {
        if (loading) {
            loading.hidden = true;
        }
        loading?.classList.remove('has-message');
        frame?.classList.remove('is-loading');
    };

    const saveProgress = async (keepalive = false, force = false) => {
        if (!Number.isFinite(video.duration) || video.duration <= 0) {
            return false;
        }

        const position = Math.max(0, Math.min(video.currentTime, video.duration));
        if (!keepalive && !force && lastSavedAt >= 0 && Math.abs(position - lastSavedAt) < 8) {
            return true;
        }

        if (saving) {
            if (!force) {
                return saving;
            }

            if (!await saving) {
                return false;
            }
        }

        if (status) {
            status.textContent = 'Saving…';
        }

        const request = fetch(playerPage.dataset.progressUrl, {
            method: 'POST',
            keepalive,
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify({ position, duration: video.duration }),
        });

        saving = request
            .then((response) => {
                if (!response.ok) {
                    throw new Error(`Progress save failed (${response.status}).`);
                }

                lastSavedAt = position;
                if (status) {
                    status.textContent = 'Progress saved';
                }

                return true;
            })
            .catch((error) => {
                console.error(error);
                if (status) {
                    status.textContent = 'Progress could not be saved. Check your connection.';
                }

                return false;
            })
            .finally(() => {
                saving = null;
            });

        return saving;
    };

    const formatTime = (seconds) => {
        if (!Number.isFinite(seconds) || seconds < 0) {
            return '00:00';
        }

        const totalSeconds = Math.floor(seconds);
        const hours = Math.floor(totalSeconds / 3600);
        const minutes = Math.floor((totalSeconds % 3600) / 60);
        const remainingSeconds = totalSeconds % 60;
        const paddedMinutes = String(minutes).padStart(2, '0');
        const paddedSeconds = String(remainingSeconds).padStart(2, '0');

        return hours > 0
            ? `${hours}:${paddedMinutes}:${paddedSeconds}`
            : `${paddedMinutes}:${paddedSeconds}`;
    };

    const updateTimeAndSeek = () => {
        const duration = Number.isFinite(video.duration) ? video.duration : 0;
        const currentTime = Number.isFinite(video.currentTime) ? video.currentTime : 0;

        if (currentTimeLabel) {
            currentTimeLabel.textContent = formatTime(currentTime);
        }

        if (durationLabel) {
            durationLabel.textContent = formatTime(duration);
        }

        if (seek) {
            seek.value = duration > 0 ? String(Math.round((currentTime / duration) * Number(seek.max))) : '0';
            seek.style.setProperty('--range-progress', `${duration > 0 ? (currentTime / duration) * 100 : 0}%`);
            seek.setAttribute('aria-valuetext', `${formatTime(currentTime)} of ${formatTime(duration)}`);
        }
    };

    const updatePlaybackState = () => {
        const isPlaying = !video.paused && !video.ended;
        frame?.classList.toggle('is-playing', isPlaying);
        frame?.classList.toggle('is-paused', !isPlaying);
        document.querySelector('#play-toggle')?.setAttribute('aria-label', isPlaying ? 'Pause' : 'Play');
        document.querySelector('#center-play')?.setAttribute('aria-label', isPlaying ? `Pause ${mediaLabel}` : `Play ${mediaLabel}`);
    };

    const showControls = (hideAfterDelay = true) => {
        if (!frame) {
            return;
        }

        window.clearTimeout(hideControlsTimer);
        frame.classList.remove('controls-hidden');
        updateCaptionPosition();

        if (hideAfterDelay && !video.paused) {
            hideControlsTimer = window.setTimeout(() => {
                if (!document.activeElement?.matches(':focus-visible') && brightnessPopover?.hidden !== false) {
                    frame.classList.add('controls-hidden');
                    updateCaptionPosition();
                }
            }, 2800);
        }
    };

    const playOrPause = () => {
        if (video.paused || video.ended) {
            video.play().catch((error) => {
                console.error(error);
                if (status) {
                    status.textContent = 'Playback could not start. Press play to try again.';
                }
            });
        } else {
            video.pause();
        }
    };

    const showSkipFeedback = (seconds) => {
        if (!skipFeedback) {
            return;
        }

        const sign = seconds > 0 ? '+' : '−';
        skipFeedback.textContent = `${sign}${Math.abs(seconds)} seconds`;
        skipFeedback.classList.add('is-visible');
        window.clearTimeout(skipFeedbackTimer);
        skipFeedbackTimer = window.setTimeout(() => {
            skipFeedback.classList.remove('is-visible');
        }, 700);
    };

    const seekBy = (seconds) => {
        if (!Number.isFinite(video.duration) || video.duration <= 0) {
            return;
        }

        const previousTime = video.currentTime;
        video.currentTime = Math.max(0, Math.min(video.duration, previousTime + seconds));
        showSkipFeedback(Math.round(video.currentTime - previousTime));
        updateTimeAndSeek();
        showControls();
        saveProgress(false, true);
    };

    const updateVolume = () => {
        if (volume) {
            volume.value = String(video.muted ? 0 : video.volume);
            volume.style.setProperty('--range-progress', `${(video.muted ? 0 : video.volume) * 100}%`);
        }

        const isMuted = video.muted || video.volume === 0;
        muteToggle?.setAttribute('aria-label', isMuted ? 'Unmute' : 'Mute');
    };

    const updateBrightness = () => {
        if (!brightnessSlider) {
            return;
        }

        const level = Number(brightnessSlider.value);
        const min = Number(brightnessSlider.min);
        const max = Number(brightnessSlider.max);

        video.style.filter = `brightness(${level / 100})`;
        brightnessSlider.style.setProperty('--range-progress', `${((level - min) / (max - min)) * 100}%`);
        brightnessSlider.setAttribute('aria-valuetext', `${level}%`);

        if (brightnessValue) {
            brightnessValue.value = `${level}%`;
            brightnessValue.textContent = `${level}%`;
        }
    };

    const showAdjustmentFeedback = (side, label, value, min, max) => {
        if (!adjustmentFeedback || max <= min) {
            return;
        }

        const percentage = Math.round(((value - min) / (max - min)) * 100);
        adjustmentFeedback.dataset.side = side;
        adjustmentLabel.textContent = label;
        adjustmentValue.textContent = `${Math.round(value)}%`;
        adjustmentMeterFill.style.transform = `scaleX(${percentage / 100})`;
        adjustmentFeedback.classList.add('is-visible');
        window.clearTimeout(adjustmentFeedbackTimer);
        adjustmentFeedbackTimer = window.setTimeout(() => {
            adjustmentFeedback.classList.remove('is-visible');
        }, 900);
    };

    const setBrightnessPopoverOpen = (isOpen) => {
        if (!brightnessPopover || !brightnessToggle) {
            return;
        }

        brightnessPopover.hidden = !isOpen;
        brightnessToggle.setAttribute('aria-expanded', String(isOpen));
        showControls(!isOpen);
    };

    const getSubtitleChoice = (choice) => Array.from(subtitleOptions?.querySelectorAll('[data-subtitle-choice]') || [])
        .find((button) => button.dataset.subtitleChoice === choice);

    const updateSubtitleSelection = () => {
        const selectedOption = getSubtitleChoice(selectedSubtitleChoice);

        if (selectedOption && subtitleOptions) {
            subtitleOptions.value = selectedSubtitleChoice;
        }

        if (mediaActions && subtitleDownload) {
            const downloadUrl = new URL(mediaActions.dataset.videoDownloadUrl, window.location.origin);
            downloadUrl.searchParams.set('subtitle', selectedSubtitleChoice);
            subtitleDownload.href = downloadUrl.toString();
        }
    };

    const persistSubtitlePreference = (choice) => {
        const option = getSubtitleChoice(choice);
        const language = option?.dataset.subtitlePreferenceLanguage;
        const preferenceUrl = mediaActions?.dataset.subtitlePreferenceUrl;
        if (!language || !preferenceUrl) {
            return;
        }

        subtitlePreferenceSave = subtitlePreferenceSave
            .then(async () => {
                const response = await fetch(preferenceUrl, {
                    method: 'PATCH',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': mediaActions.dataset.csrfToken || '',
                    },
                    body: JSON.stringify({ language }),
                });
                if (!response.ok) {
                    throw new Error(`Subtitle preference update failed (${response.status}).`);
                }

                if (selectedSubtitleChoice === choice && status) {
                    status.textContent = mediaActions.dataset.subtitlePreferenceSaved || 'Subtitle preference saved.';
                }
            })
            .catch((error) => {
                console.error(error);
                if (selectedSubtitleChoice === choice && status) {
                    status.textContent = mediaActions.dataset.subtitlePreferenceError
                        || 'Your subtitle preference could not be saved.';
                }
            });
    };

    const updateCaptions = () => {
        const captionTracks = Array.from(video.textTracks).filter((track) => ['captions', 'subtitles'].includes(track.kind));
        for (const track of captionTracks) {
            track.mode = 'disabled';
        }

        if (captionsEnabled) {
            const selectedTrackElement = Array.from(video.querySelectorAll('track[kind="subtitles"]'))
                .find((track) => track.dataset.subtitleChoice === activeSubtitleChoice);
            if (selectedTrackElement?.track) {
                selectedTrackElement.track.mode = 'showing';
            }
        }

        updateSubtitleSelection();

        if (captionTracks.length > 0 && captionsEnabled) {
            updateCaptionPosition();
        }
    };

    const updateCaptionPosition = () => {
        if (usesFilmohubSubtitleStyle && typeof VTTCue !== 'undefined') {
            for (const track of video.textTracks) {
                if (!track.cues) {
                    continue;
                }

                for (const cue of track.cues) {
                    if (!(cue instanceof VTTCue) || adjustedSubtitleCues.has(cue)) {
                        continue;
                    }

                    const advance = Math.min(filmohubSubtitleAdvanceSeconds, Math.max(0, cue.startTime));
                    if (advance > 0) {
                        cue.startTime -= advance;
                        cue.endTime = Math.max(cue.startTime, cue.endTime - advance);
                    }
                    adjustedSubtitleCues.add(cue);
                }
            }
        }

        if (typeof VTTCue === 'undefined' || !frame) {
            return;
        }

        const frameHeight = frame.clientHeight;
        if (frameHeight === 0) {
            return;
        }

        const controlsVisible = !frame.classList.contains('controls-hidden');
        const controlsHeight = controlsVisible
            ? document.querySelector('#player-controls')?.getBoundingClientRect().height ?? 0
            : 0;
        const filmohubSubtitleLine = usesFilmohubSubtitleStyle ? 87 : 92;
        const safeLine = controlsVisible
            ? Math.max(
                55,
                Math.min(
                    filmohubSubtitleLine,
                    Math.floor(((frameHeight - controlsHeight - 12) / frameHeight) * 100)
                        - (usesFilmohubSubtitleStyle ? 5 : 0),
                ),
            )
            : filmohubSubtitleLine;

        for (const track of video.textTracks) {
            if (!track.cues) {
                continue;
            }

            for (const cue of track.cues) {
                if (!(cue instanceof VTTCue)) {
                    continue;
                }

                cue.snapToLines = false;
                cue.line = safeLine;
                cue.lineAlign = 'end';
                cue.position = 50;
                cue.positionAlign = 'center';
                cue.size = 90;
                cue.align = 'center';
            }
        }
    };

    const selectSubtitleChoice = (button) => {
        const choice = button.dataset.subtitleChoice;
        if (!choice) {
            return;
        }

        if (choice === activeSubtitleChoice) {
            updateCaptions();
            return;
        }

        activeSubtitleChoice = choice;
        captionsEnabled = !['off', 'burned-in', 'unknown'].includes(choice);
        for (const track of Array.from(video.textTracks)) {
            if (['captions', 'subtitles'].includes(track.kind)) {
                track.mode = 'disabled';
            }
        }
        video.querySelectorAll('track[kind="subtitles"]').forEach((track) => track.remove());

        if (captionsEnabled && button.dataset.subtitleUrl) {
            const track = document.createElement('track');
            track.kind = 'subtitles';
            track.src = button.dataset.subtitleUrl;
            track.dataset.subtitleChoice = choice;
            track.srclang = button.dataset.subtitleLanguage || 'en';
            track.label = button.dataset.subtitleLabel || 'Subtitles';
            track.default = true;
            track.addEventListener('load', () => {
                if (activeSubtitleChoice === choice && captionsEnabled) {
                    updateCaptions();
                }
            }, { once: true });
            track.addEventListener('error', () => {
                if (status) {
                    status.textContent = 'The selected subtitles could not be loaded.';
                }
            }, { once: true });
            video.append(track);
        }

        updateCaptions();
    };

    const createSubtitleChoice = (track) => {
        const option = document.createElement('option');
        option.value = `track-${track.id}`;
        option.dataset.subtitleChoice = option.value;
        option.dataset.subtitleUrl = track.playback_url;
        option.dataset.subtitleLanguage = String(track.language || '').toLowerCase();
        option.dataset.subtitlePreferenceLanguage = option.dataset.subtitleLanguage;
        option.dataset.subtitleName = track.language_name || track.language;
        option.dataset.subtitleLabel = track.label || track.language_name || track.language;
        option.dataset.subtitleTranslationType = track.translation_type || '';
        const translationLabel = option.dataset.subtitleTranslationType === 'machine_translated'
            ? ' · MACHINE TRANSLATED'
            : '';
        option.textContent = `${option.dataset.subtitleName} (${option.dataset.subtitleLanguage.toUpperCase()})${translationLabel}`;

        return option;
    };

    updateSubtitleSelection();

    const setSubtitleSearchMessage = (message, state = 'ready') => {
        if (!subtitleSearchFeedback) {
            return;
        }

        subtitleSearchFeedback.textContent = message;
        subtitleSearchFeedback.dataset.state = state;
        subtitleSearchFeedback.hidden = message === '';
    };

    const setSubtitleSearchLoading = (isLoading) => {
        if (subtitleSearchSpinner) {
            subtitleSearchSpinner.hidden = !isLoading;
        }
        subtitleSearchForm?.querySelector('button[type="submit"]')?.toggleAttribute('disabled', isLoading);
    };

    subtitleSearchToggle?.addEventListener('click', () => {
        const isOpen = subtitleSearchPanel?.hidden ?? true;
        if (subtitleSearchPanel) {
            subtitleSearchPanel.hidden = !isOpen;
        }
        subtitleSearchToggle.setAttribute('aria-expanded', String(isOpen));
        if (isOpen) {
            subtitleSearchForm?.querySelector('select')?.focus();
        }
    });

    subtitleSearchForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!mediaActions || !subtitleSearchResults) {
            return;
        }

        const searchUrl = new URL(mediaActions.dataset.subtitleSearchUrl, window.location.origin);
        searchUrl.searchParams.set('language', String(new FormData(subtitleSearchForm).get('language') || 'all'));
        subtitleSearchResults.replaceChildren();
        subtitleSearchResults.dataset.searchId = '';
        setSubtitleSearchLoading(true);
        setSubtitleSearchMessage('Searching available subtitles…', 'busy');

        try {
            const response = await fetch(searchUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            const payload = await response.json();
            if (payload.status === 'no_match') {
                setSubtitleSearchMessage('No matching subtitle was found for that language.', 'ready');
                return;
            }
            if (payload.status === 'not_configured' || payload.status === 'unavailable') {
                setSubtitleSearchMessage(
                    payload.message || 'Subtitle providers are temporarily unavailable.',
                    'warning',
                );
                return;
            }
            if (!response.ok) {
                throw new Error(payload.message || `Subtitle search failed with HTTP ${response.status}.`);
            }
            if (payload.status !== 'available' || !Array.isArray(payload.results) || typeof payload.search_id !== 'string') {
                throw new Error('Subtitle search returned an unexpected response.');
            }

            subtitleSearchResults.dataset.searchId = payload.search_id;
            const results = document.createDocumentFragment();
            let renderedResults = 0;
            for (const candidate of payload.results) {
                const languageCode = String(candidate.language_code || '').toLowerCase();
                const languageAlreadyAvailable = Array.from(subtitleOptions?.options || [])
                    .some((option) => option.dataset.subtitleLanguage === languageCode);
                if (languageAlreadyAvailable) {
                    continue;
                }

                const button = document.createElement('button');
                button.className = 'subtitle-search-result';
                button.type = 'button';
                button.dataset.subtitleCandidate = '';
                button.dataset.candidateIndex = String(candidate.index);
                const badge = document.createElement('span');
                badge.className = 'subtitle-version-code';
                badge.textContent = languageCode.toUpperCase();
                const copy = document.createElement('span');
                copy.className = 'subtitle-version-copy';
                const name = document.createElement('strong');
                name.textContent = `${candidate.language || 'Subtitle'} · ${candidate.provider || 'Provider'}`;
                const details = document.createElement('small');
                const translationLabel = candidate.translation_type === 'machine_translated'
                    ? 'MACHINE TRANSLATED · '
                    : '';
                details.textContent = `${translationLabel}${candidate.release_name || candidate.filename || 'Search result'}`;
                copy.append(name, details);
                button.append(badge, copy);
                results.append(button);
                renderedResults += 1;
            }
            subtitleSearchResults.append(results);
            if (renderedResults === 0) {
                setSubtitleSearchMessage('This subtitle language is already available.', 'ready');
            } else {
                setSubtitleSearchMessage(
                    payload.partial
                        ? 'Subtitle matches found. Some providers are unavailable; choose a result to validate it.'
                        : 'Subtitle matches found. Choose a result to validate and add it.',
                    payload.partial ? 'warning' : 'ready',
                );
            }
        } catch (error) {
            console.error(error);
            setSubtitleSearchMessage(error instanceof Error ? error.message : 'Subtitle search failed. Try again.', 'error');
        } finally {
            setSubtitleSearchLoading(false);
        }
    });

    subtitleSearchResults?.addEventListener('click', async (event) => {
        const button = event.target instanceof Element
            ? event.target.closest('[data-subtitle-candidate]')
            : null;
        if (!button || !mediaActions || !subtitleSearchResults || !subtitleOptions) {
            return;
        }

        const searchId = subtitleSearchResults.dataset.searchId;
        if (!searchId) {
            setSubtitleSearchMessage('Search for subtitles again before choosing a result.', 'error');
            return;
        }

        button.disabled = true;
        if (subtitleSearchSpinner) {
            subtitleSearchSpinner.hidden = false;
        }
        setSubtitleSearchMessage('Downloading and validating the selected subtitle…', 'busy');

        try {
            const body = new URLSearchParams({
                _token: mediaActions.dataset.csrfToken || '',
                search_id: searchId,
                candidate_index: button.dataset.candidateIndex || '',
            });
            const response = await fetch(mediaActions.dataset.subtitleSelectUrl, {
                method: 'POST',
                body,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            const payload = await response.json();
            if (!response.ok || !payload.track) {
                const validationMessage = Object.values(payload.errors || {}).flat().join(' ');
                throw new Error(payload.message || validationMessage || `Subtitle selection failed with HTTP ${response.status}.`);
            }

            const { track } = payload;
            if (track.validation_status !== 'validated') {
                throw new Error('The subtitle did not pass validation and was not added.');
            }
            const choice = `track-${track.id}`;
            let trackButton = getSubtitleChoice(choice);
            if (!trackButton) {
                trackButton = createSubtitleChoice(track);
                subtitleOptions.append(trackButton);
            }

            selectedSubtitleChoice = choice;
            updateSubtitleSelection();
            selectSubtitleChoice(trackButton);
            persistSubtitlePreference(choice);
            button.remove();
            setSubtitleSearchMessage(
                `${track.language_name || track.language} subtitle found, validated, and added.`,
                'ready',
            );
        } catch (error) {
            console.error(error);
            setSubtitleSearchMessage(error instanceof Error ? error.message : 'The selected subtitles could not be added.', 'error');
        } finally {
            button.disabled = false;
            if (subtitleSearchSpinner) {
                subtitleSearchSpinner.hidden = true;
            }
        }
    });

    const updateFullscreen = () => {
        const isFullscreen = document.fullscreenElement === frame || document.webkitFullscreenElement === frame;
        fullscreenToggle?.setAttribute('aria-label', isFullscreen ? 'Exit fullscreen' : 'Enter fullscreen');
        const isMobileTouchFullscreen = isMobileFullscreenTouch();
        frame?.classList.toggle('is-mobile-touch-fullscreen', isMobileTouchFullscreen);
        mobileGestureHint?.classList.toggle('is-visible', isMobileTouchFullscreen);
        window.clearTimeout(mobileGestureHintTimer);

        if (isMobileTouchFullscreen) {
            showControls();
            mobileGestureHintTimer = window.setTimeout(() => {
                mobileGestureHint?.classList.remove('is-visible');
            }, 3600);
        }
    };

    const toggleFullscreen = async () => {
        try {
            if (document.fullscreenElement || document.webkitFullscreenElement) {
                if (document.exitFullscreen) {
                    await document.exitFullscreen();
                } else {
                    document.webkitExitFullscreen?.();
                }
            } else if (frame?.requestFullscreen) {
                await frame.requestFullscreen();
            } else if (frame?.webkitRequestFullscreen) {
                frame.webkitRequestFullscreen();
            } else if (video.webkitEnterFullscreen) {
                video.webkitEnterFullscreen();
            } else if (status) {
                status.textContent = 'Fullscreen is not supported by this browser.';
            }
        } catch (error) {
            console.error(error);
            if (status) {
                status.textContent = 'Fullscreen could not be opened.';
            }
        }
    };

    const registerDoubleTap = (button, direction) => {
        let lastTap = 0;
        let tapTimer;

        button?.addEventListener('click', (event) => {
            if (skipNextTapZoneClick) {
                skipNextTapZoneClick = false;
                event.preventDefault();
                return;
            }

            event.preventDefault();
            showControls();
            if (event.detail > 0) {
                button.blur();
            }

            if (event.detail === 0) {
                window.clearTimeout(tapTimer);
                seekBy(direction * 10);
                return;
            }

            const now = performance.now();
            if (now - lastTap <= 360) {
                window.clearTimeout(tapTimer);
                lastTap = 0;
                seekBy(direction * 10);
                if (event.detail > 0) {
                    button.blur();
                }
                return;
            }

            lastTap = now;
            tapTimer = window.setTimeout(() => {
                lastTap = 0;
                playOrPause();
            }, 360);
        });
    };

    registerDoubleTap(document.querySelector('#tap-backward'), -1);
    registerDoubleTap(document.querySelector('#tap-forward'), 1);
    document.querySelector('#play-toggle')?.addEventListener('click', playOrPause);
    document.querySelector('#center-play')?.addEventListener('click', playOrPause);

    seek?.addEventListener('input', () => {
        if (Number.isFinite(video.duration) && video.duration > 0) {
            video.currentTime = (Number(seek.value) / Number(seek.max)) * video.duration;
            updateTimeAndSeek();
        }

        showControls();
    });
    seek?.addEventListener('change', () => saveProgress(false, true));

    volume?.addEventListener('input', () => {
        video.volume = Number(volume.value);
        video.muted = video.volume === 0;
        updateVolume();
        showControls();
    });
    brightnessToggle?.addEventListener('click', () => {
        setBrightnessPopoverOpen(brightnessPopover?.hidden ?? true);
    });
    brightnessSlider?.addEventListener('input', () => {
        updateBrightness();
        showControls();
    });
    document.addEventListener('pointerdown', (event) => {
        if (
            brightnessPopover
            && !brightnessPopover.hidden
            && event.target instanceof Node
            && !brightnessControl?.contains(event.target)
        ) {
            setBrightnessPopoverOpen(false);
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && brightnessPopover && !brightnessPopover.hidden) {
            setBrightnessPopoverOpen(false);
            brightnessToggle?.focus();
        }
    });
    muteToggle?.addEventListener('click', () => {
        if (video.muted || video.volume === 0) {
            video.muted = false;
            if (video.volume === 0) {
                video.volume = 0.5;
            }
        } else {
            video.muted = true;
        }
        updateVolume();
    });

    speed?.addEventListener('change', () => {
        video.playbackRate = Number(speed.value);
        showControls();
    });

    subtitleOptions?.addEventListener('change', () => {
        const button = getSubtitleChoice(subtitleOptions.value);
        if (!button) {
            return;
        }

        selectedSubtitleChoice = button.dataset.subtitleChoice;
        updateSubtitleSelection();
        selectSubtitleChoice(button);
        persistSubtitlePreference(selectedSubtitleChoice);
        showControls();
    });
    video.textTracks?.addEventListener('addtrack', updateCaptions);
    video.querySelectorAll('track[kind="subtitles"]').forEach((track) => {
        track.addEventListener('load', () => {
            if (usesFilmohubSubtitleStyle) {
                updateCaptions();
            }
            updateCaptionPosition();
        }, { once: true });
    });
    if (usesFilmohubSubtitleStyle) {
        video.addEventListener('play', updateCaptions);
    }
    window.addEventListener('resize', updateCaptionPosition);
    updateCaptions();

    fullscreenToggle?.addEventListener('click', toggleFullscreen);
    pipToggle?.addEventListener('click', async () => {
        try {
            if (document.pictureInPictureElement) {
                await document.exitPictureInPicture();
            } else if (video.readyState >= 1 && document.pictureInPictureEnabled) {
                await video.requestPictureInPicture();
            } else if (status) {
                status.textContent = 'Picture-in-picture is not supported by this browser.';
            }
        } catch (error) {
            console.error(error);
            if (status) {
                status.textContent = 'Picture-in-picture could not be opened.';
            }
        }
    });
    document.addEventListener('enterpictureinpicture', () => pipToggle?.setAttribute('aria-label', 'Exit picture-in-picture'));
    document.addEventListener('leavepictureinpicture', () => pipToggle?.setAttribute('aria-label', 'Enter picture-in-picture'));
    document.addEventListener('fullscreenchange', () => {
        updateFullscreen();
        updateCaptionPosition();
    });
    document.addEventListener('webkitfullscreenchange', () => {
        updateFullscreen();
        updateCaptionPosition();
    });
    frame?.addEventListener('pointerenter', () => showControls());
    frame?.addEventListener('pointermove', () => showControls());
    frame?.addEventListener('pointerleave', (event) => {
        if (brightnessPopover && !brightnessPopover.hidden) {
            return;
        }

        if ((event.pointerType === 'mouse' || event.pointerType === 'pen') && !video.paused) {
            if (document.activeElement?.matches(':focus-visible')) {
                return;
            }

            window.clearTimeout(hideControlsTimer);
            frame.classList.add('controls-hidden');
            updateCaptionPosition();
        }
    });
    frame?.addEventListener('pointerdown', (event) => {
        if (event.pointerType !== 'touch' && event.pointerType !== 'pen') {
            return;
        }
        swipeStart = { x: event.clientX, y: event.clientY };
    });
    frame?.addEventListener('pointerup', (event) => {
        if (!swipeStart || (event.pointerType !== 'touch' && event.pointerType !== 'pen')) {
            swipeStart = null;
            return;
        }
        const horizontalDistance = event.clientX - swipeStart.x;
        const verticalDistance = event.clientY - swipeStart.y;
        if (
            !adjustmentGesture?.active
            && Math.abs(horizontalDistance) >= 55
            && Math.abs(horizontalDistance) > Math.abs(verticalDistance)
        ) {
            seekBy(horizontalDistance > 0 ? 10 : -10);
        }
        swipeStart = null;
    });
    frame?.addEventListener('pointerdown', (event) => {
        if (event.pointerType !== 'touch') {
            return;
        }
        previousPlaybackRate = video.playbackRate;
        window.clearTimeout(longPressTimer);
        longPressTimer = window.setTimeout(() => {
            video.playbackRate = 2;
            if (status) status.textContent = '2× playback';
        }, 520);
    });
    const endLongPress = () => {
        window.clearTimeout(longPressTimer);
        if (video.playbackRate === 2) {
            video.playbackRate = previousPlaybackRate;
            if (status) status.textContent = '';
        }
    };
    frame?.addEventListener('pointerdown', (event) => {
        if (
            event.pointerType !== 'touch'
            || !isMobileFullscreenTouch()
            || (event.target instanceof Element && event.target.closest('.player-controls-overlay, .player-center-play'))
        ) {
            return;
        }

        const bounds = frame.getBoundingClientRect();
        const relativeX = event.clientX - bounds.left;
        const side = relativeX <= bounds.width * 0.36
            ? 'left'
            : relativeX >= bounds.width * 0.64
                ? 'right'
                : null;
        const control = side === 'left' ? brightnessSlider : volume;

        if (!side || !control) {
            return;
        }

        adjustmentGesture = {
            pointerId: event.pointerId,
            side,
            startX: event.clientX,
            startY: event.clientY,
            height: Math.max(1, bounds.height),
            startValue: side === 'left'
                ? Number(brightnessSlider.value)
                : (video.muted ? 0 : video.volume),
            active: false,
        };
    });
    frame?.addEventListener('pointermove', (event) => {
        if (!adjustmentGesture || adjustmentGesture.pointerId !== event.pointerId) {
            return;
        }

        if (!isMobileFullscreenTouch()) {
            adjustmentGesture = null;
            return;
        }

        const verticalDistance = adjustmentGesture.startY - event.clientY;
        const horizontalDistance = event.clientX - adjustmentGesture.startX;

        if (!adjustmentGesture.active) {
            if (Math.abs(verticalDistance) < 8) {
                return;
            }

            if (Math.abs(verticalDistance) <= Math.abs(horizontalDistance)) {
                adjustmentGesture = null;
                return;
            }

            adjustmentGesture.active = true;
            window.clearTimeout(longPressTimer);
            endLongPress();
        }

        const control = adjustmentGesture.side === 'left' ? brightnessSlider : volume;
        if (!control) {
            return;
        }

        const min = Number(control.min);
        const max = Number(control.max);
        const step = Number(control.step) || 1;
        const rawValue = adjustmentGesture.startValue + (verticalDistance / adjustmentGesture.height) * (max - min);
        const value = Number(Math.max(min, Math.min(max, min + Math.round((rawValue - min) / step) * step)).toFixed(2));
        control.value = String(value);

        if (adjustmentGesture.side === 'left') {
            updateBrightness();
            showAdjustmentFeedback('left', 'Brightness', value, min, max);
        } else {
            video.volume = value;
            const canSetVolume = Math.abs(video.volume - value) < 0.01;
            if (canSetVolume) {
                video.muted = value === 0;
            }
            updateVolume();
            const appliedVolume = video.muted ? 0 : video.volume;
            showAdjustmentFeedback(
                'right',
                canSetVolume ? 'Volume' : 'Device volume',
                appliedVolume * 100,
                0,
                100,
            );
        }
    });
    frame?.addEventListener('pointerup', (event) => {
        if (!adjustmentGesture || adjustmentGesture.pointerId !== event.pointerId) {
            return;
        }

        if (adjustmentGesture.active) {
            skipNextTapZoneClick = true;
            window.setTimeout(() => {
                skipNextTapZoneClick = false;
            }, 0);
        }

        adjustmentGesture = null;
    });
    frame?.addEventListener('click', (event) => {
        if (!skipNextTapZoneClick) {
            return;
        }

        skipNextTapZoneClick = false;
        event.preventDefault();
        event.stopPropagation();
    }, true);
    frame?.addEventListener('pointercancel', (event) => {
        if (adjustmentGesture?.pointerId === event.pointerId) {
            adjustmentGesture = null;
        }
        swipeStart = null;
    });
    frame?.addEventListener('pointerup', endLongPress);
    frame?.addEventListener('pointercancel', endLongPress);
    frame?.addEventListener('focusout', (event) => {
        if (!event.relatedTarget || !frame.contains(event.relatedTarget)) {
            showControls();
        }
    });
    frame?.addEventListener('pointerdown', (event) => {
        if (event.pointerType === 'touch') {
            showControls();
        }
    });
    video.addEventListener('click', playOrPause);

    document.addEventListener('keydown', (event) => {
        if (event.altKey || event.ctrlKey || event.metaKey || event.target.closest?.('input, select, textarea, [contenteditable="true"]')) {
            return;
        }

        const key = event.key.toLowerCase();
        if (event.code === 'Space' || key === 'k') {
            event.preventDefault();
            playOrPause();
        } else if (key === 'arrowleft') {
            event.preventDefault();
            seekBy(-10);
        } else if (key === 'arrowright') {
            event.preventDefault();
            seekBy(10);
        } else if (key === 'arrowup' || key === 'arrowdown') {
            event.preventDefault();
            video.volume = Math.max(0, Math.min(1, video.volume + (key === 'arrowup' ? 0.05 : -0.05)));
            video.muted = video.volume === 0;
            updateVolume();
        } else if (key === 'm') {
            video.muted = !video.muted;
            updateVolume();
        } else if (key === 'f') {
            toggleFullscreen();
        } else if (key === 'c' && subtitleOptions && activeSubtitleChoice !== 'off') {
            captionsEnabled = !captionsEnabled;
            updateCaptions();
        }

        showControls();
    });

    video.addEventListener('loadedmetadata', () => {
        if (resumeAt > 3 && resumeAt < video.duration - 3) {
            video.currentTime = resumeAt;
        }

        updateTimeAndSeek();
        updateVolume();
        updateCaptions();
        updatePlaybackState();

    });

    video.addEventListener('canplay', () => {
        hideLoading();
    });

    video.addEventListener('loadeddata', () => {
        hideLoading();
    });

    video.addEventListener('playing', () => {
        hideLoading();
    });

    video.addEventListener('waiting', () => {
        if (video.paused || video.readyState >= HTMLMediaElement.HAVE_FUTURE_DATA) {
            return;
        }
        showLoading(`Buffering ${mediaLabel}`);
    });

    video.addEventListener('error', () => {
        showLoadingMessage('This video could not be loaded. Check the file and try again.');
        const streamUrl = video.currentSrc || video.querySelector('source')?.src;
        if (streamUrl) {
            fetch(streamUrl, {
                method: 'HEAD',
                cache: 'no-store',
                credentials: 'same-origin',
            }).then((response) => {
                showLoadingMessage(`The video stream returned HTTP ${response.status}.`);
            }).catch(() => {
                showLoadingMessage('The video stream could not be reached.');
            });
        }
        showControls(false);
    });

    video.addEventListener('timeupdate', () => {
        updateTimeAndSeek();
        if (Math.abs(video.currentTime - lastSavedAt) >= 10) {
            saveProgress();
        }
    });

    video.addEventListener('pause', () => {
        updatePlaybackState();
        showControls(false);
        if (!video.ended) {
            saveProgress();
        }
    });

    video.addEventListener('play', updatePlaybackState);
    video.addEventListener('playing', () => {
        hideLoading();
        updatePlaybackState();
        showControls();
    });
    video.addEventListener('durationchange', updateTimeAndSeek);
    video.addEventListener('volumechange', updateVolume);

    if (video.readyState >= HTMLMediaElement.HAVE_FUTURE_DATA) {
        hideLoading();
    }

    video.addEventListener('ended', () => {
        updatePlaybackState();
        void saveProgress(true, true);

        if (nextUrl) {
            const overlay = frame?.querySelector('#up-next-overlay');
            let seconds = 5;
            let countdownTimer;
            if (!overlay) {
                return;
            }

            overlay.hidden = false;
            window.requestAnimationFrame(() => overlay.classList.add('is-visible'));
            const countdown = overlay?.querySelector('b');
            const cancel = overlay?.querySelector('[data-up-next-cancel]');
            countdownTimer = window.setInterval(() => {
                seconds -= 1;
                if (countdown) countdown.textContent = String(seconds);
                if (seconds <= 0) {
                    window.clearInterval(countdownTimer);
                    window.location.assign(nextUrl);
                }
            }, 1000);
            cancel?.addEventListener('click', () => {
                window.clearInterval(countdownTimer);
                overlay.hidden = true;
                cancel.blur();
            });
        }
    });

    window.addEventListener('pagehide', () => {
        saveProgress(true);
    });

    updatePlaybackState();
    updateVolume();
    updateBrightness();
    updateTimeAndSeek();
}

const mobileMenuToggle = document.querySelector('[data-mobile-menu-toggle]');
const mobileAppNav = document.querySelector('.mobile-app-nav');
if (mobileAppNav instanceof HTMLElement) {
    const editableControlSelector = 'input:not([type="button"]):not([type="submit"]):not([type="reset"]):not([type="checkbox"]):not([type="radio"]):not([type="hidden"]), textarea, select, [contenteditable="true"]';

    const updateMobileAppNavForFocus = () => {
        const activeElement = document.activeElement;
        const shouldHideNav = window.matchMedia('(max-width: 700px)').matches
            && activeElement instanceof Element
            && activeElement.matches(editableControlSelector);

        mobileAppNav.classList.toggle('is-input-focused', shouldHideNav);
        document.body.classList.toggle('mobile-input-focused', shouldHideNav);

        if (shouldHideNav) {
            mobileAppNav.setAttribute('aria-hidden', 'true');
            mobileAppNav.setAttribute('inert', '');
        } else {
            mobileAppNav.removeAttribute('aria-hidden');
            mobileAppNav.removeAttribute('inert');
        }
    };

    document.addEventListener('focusin', updateMobileAppNavForFocus);
    document.addEventListener('focusout', () => window.requestAnimationFrame(updateMobileAppNavForFocus));
    window.addEventListener('resize', updateMobileAppNavForFocus);
    updateMobileAppNavForFocus();
}
if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(console.error));
}
const mobileMenu = document.querySelector('[data-mobile-menu]');
if (mobileMenuToggle && mobileMenu) {
    const mobileMenuCloseButtons = mobileMenu.querySelectorAll('[data-mobile-menu-close]');
    let menuCloseTimer;

    const closeMobileMenu = () => {
        mobileMenu.classList.remove('is-open');
        mobileMenuToggle.setAttribute('aria-expanded', 'false');
        document.body.classList.remove('mobile-menu-open');
        window.clearTimeout(menuCloseTimer);
        menuCloseTimer = window.setTimeout(() => {
            mobileMenu.hidden = true;
        }, 220);
    };

    const openMobileMenu = () => {
        window.clearTimeout(menuCloseTimer);
        mobileMenu.hidden = false;
        mobileMenuToggle.setAttribute('aria-expanded', 'true');
        document.body.classList.add('mobile-menu-open');
        window.requestAnimationFrame(() => mobileMenu.classList.add('is-open'));
        mobileMenu.querySelector('.mobile-menu-close')?.focus();
    };

    mobileMenuToggle.addEventListener('click', () => {
        if (mobileMenuToggle.getAttribute('aria-expanded') === 'true') {
            closeMobileMenu();
        } else {
            openMobileMenu();
        }
    });
    mobileMenuCloseButtons.forEach((button) => button.addEventListener('click', closeMobileMenu));
    mobileMenu.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeMobileMenu();
            mobileMenuToggle.focus();
        }
    });
    mobileMenu.querySelectorAll('a').forEach((link) => link.addEventListener('click', closeMobileMenu));
}

const moviePage = null;
const movieVideo = null;

if (moviePage && movieVideo) {
    const movieFrame = document.querySelector('#movie-video-frame');
    const movieLoading = document.querySelector('#movie-video-loading');
    const progressStatus = document.querySelector('#movie-progress-status');
    const movieSeek = document.querySelector('#movie-video-seek');
    const movieCurrentTime = document.querySelector('#movie-current-time');
    const movieDuration = document.querySelector('#movie-duration-time');
    const movieVolume = document.querySelector('#movie-volume-level');
    const movieMuteToggle = document.querySelector('#movie-mute-toggle');
    const movieBrightnessControl = document.querySelector('#movie-brightness-control');
    const movieBrightnessToggle = document.querySelector('#movie-brightness-toggle');
    const movieBrightnessPopover = document.querySelector('#movie-brightness-popover');
    const movieBrightnessSlider = document.querySelector('#movie-brightness-level');
    const movieBrightnessValue = document.querySelector('#movie-brightness-value');
    const movieSpeed = document.querySelector('#movie-playback-speed');
    const movieFullscreenToggle = document.querySelector('#movie-fullscreen-toggle');
    const movieSkipFeedback = document.querySelector('#movie-skip-feedback');
    const resumeAt = Number(moviePage.dataset.resume || 0);
    let lastSavedPosition = -1;
    let pendingSave = null;
    let movieHideControlsTimer;
    let movieSkipFeedbackTimer;

    const formatMovieTime = (seconds) => {
        if (!Number.isFinite(seconds) || seconds < 0) {
            return '00:00';
        }

        const totalSeconds = Math.floor(seconds);
        const hours = Math.floor(totalSeconds / 3600);
        const minutes = Math.floor((totalSeconds % 3600) / 60);
        const remainingSeconds = totalSeconds % 60;

        return hours > 0
            ? `${hours}:${String(minutes).padStart(2, '0')}:${String(remainingSeconds).padStart(2, '0')}`
            : `${String(minutes).padStart(2, '0')}:${String(remainingSeconds).padStart(2, '0')}`;
    };

    const updateMovieTime = () => {
        const duration = Number.isFinite(movieVideo.duration) ? movieVideo.duration : 0;
        const currentTime = Number.isFinite(movieVideo.currentTime) ? movieVideo.currentTime : 0;
        if (movieCurrentTime) {
            movieCurrentTime.textContent = formatMovieTime(currentTime);
        }
        if (movieDuration) {
            movieDuration.textContent = formatMovieTime(duration);
        }
        if (movieSeek) {
            const percentage = duration > 0 ? (currentTime / duration) * 100 : 0;
            movieSeek.value = String(Math.round(percentage * 10));
            movieSeek.style.setProperty('--range-progress', `${percentage}%`);
            movieSeek.setAttribute('aria-valuetext', `${formatMovieTime(currentTime)} of ${formatMovieTime(duration)}`);
        }
    };

    const updateMoviePlaybackState = () => {
        const isPlaying = !movieVideo.paused && !movieVideo.ended;
        movieFrame?.classList.toggle('is-playing', isPlaying);
        movieFrame?.classList.toggle('is-paused', !isPlaying);
        document.querySelector('#movie-play-toggle')?.setAttribute('aria-label', isPlaying ? 'Pause' : 'Play');
        document.querySelector('#movie-center-play')?.setAttribute('aria-label', isPlaying ? 'Pause movie' : 'Play movie');
    };

    const showMovieControls = (hideAfterDelay = true) => {
        if (!movieFrame) {
            return;
        }

        window.clearTimeout(movieHideControlsTimer);
        movieFrame.classList.remove('controls-hidden');
        if (hideAfterDelay && !movieVideo.paused) {
            movieHideControlsTimer = window.setTimeout(() => {
                if (!document.activeElement?.matches(':focus-visible')) {
                    movieFrame.classList.add('controls-hidden');
                }
            }, 2800);
        }
    };

    const playOrPauseMovie = () => {
        if (movieVideo.paused || movieVideo.ended) {
            movieVideo.play().catch((error) => {
                console.error(error);
                if (progressStatus) {
                    progressStatus.textContent = 'Playback could not start. Press play to try again.';
                }
            });
        } else {
            movieVideo.pause();
        }
    };

    const seekMovieBy = (seconds) => {
        if (!Number.isFinite(movieVideo.duration) || movieVideo.duration <= 0) {
            return;
        }

        const previousTime = movieVideo.currentTime;
        movieVideo.currentTime = Math.max(0, Math.min(movieVideo.duration, previousTime + seconds));
        updateMovieTime();
        showMovieControls();
        if (movieSkipFeedback) {
            const sign = seconds > 0 ? '+' : '−';
            movieSkipFeedback.textContent = `${sign}${Math.abs(seconds)} seconds`;
            movieSkipFeedback.classList.add('is-visible');
            window.clearTimeout(movieSkipFeedbackTimer);
            movieSkipFeedbackTimer = window.setTimeout(() => {
                movieSkipFeedback.classList.remove('is-visible');
            }, 700);
        }
        void saveMovieProgress(false, true);
    };

    const updateMovieVolume = () => {
        if (movieVolume) {
            movieVolume.value = String(movieVideo.muted ? 0 : movieVideo.volume);
            movieVolume.style.setProperty('--range-progress', `${(movieVideo.muted ? 0 : movieVideo.volume) * 100}%`);
        }
        const isMuted = movieVideo.muted || movieVideo.volume === 0;
        movieMuteToggle?.setAttribute('aria-label', isMuted ? 'Unmute' : 'Mute');
    };

    const updateMovieBrightness = () => {
        if (!movieBrightnessSlider) {
            return;
        }

        const level = Number(movieBrightnessSlider.value);
        const min = Number(movieBrightnessSlider.min);
        const max = Number(movieBrightnessSlider.max);
        movieVideo.style.filter = `brightness(${level / 100})`;
        movieBrightnessSlider.style.setProperty('--range-progress', `${((level - min) / (max - min)) * 100}%`);
        movieBrightnessSlider.setAttribute('aria-valuetext', `${level}%`);
        if (movieBrightnessValue) {
            movieBrightnessValue.value = `${level}%`;
            movieBrightnessValue.textContent = `${level}%`;
        }
    };

    const setMovieBrightnessPopoverOpen = (isOpen) => {
        if (!movieBrightnessPopover || !movieBrightnessToggle) {
            return;
        }

        movieBrightnessPopover.hidden = !isOpen;
        movieBrightnessToggle.setAttribute('aria-expanded', String(isOpen));
        showMovieControls(!isOpen);
    };

    const toggleMovieFullscreen = async () => {
        try {
            if (document.fullscreenElement || document.webkitFullscreenElement) {
                if (document.exitFullscreen) {
                    await document.exitFullscreen();
                } else {
                    document.webkitExitFullscreen?.();
                }
            } else if (movieFrame?.requestFullscreen) {
                await movieFrame.requestFullscreen();
            } else if (movieFrame?.webkitRequestFullscreen) {
                movieFrame.webkitRequestFullscreen();
            } else if (movieVideo.webkitEnterFullscreen) {
                movieVideo.webkitEnterFullscreen();
            } else if (progressStatus) {
                progressStatus.textContent = 'Fullscreen is not supported by this browser.';
            }
        } catch (error) {
            console.error(error);
            if (progressStatus) {
                progressStatus.textContent = 'Fullscreen could not be opened.';
            }
        }
    };

    const saveMovieProgress = async (keepalive = false, force = false) => {
        if (!Number.isFinite(movieVideo.duration) || movieVideo.duration <= 0) {
            return false;
        }

        const position = Math.max(0, Math.min(movieVideo.currentTime, movieVideo.duration));
        if (!force && lastSavedPosition >= 0 && Math.abs(position - lastSavedPosition) < 10) {
            return true;
        }

        if (pendingSave) {
            if (!force || !await pendingSave) {
                return pendingSave;
            }
        }

        if (progressStatus) {
            progressStatus.textContent = 'Saving your place...';
        }

        pendingSave = fetch(moviePage.dataset.progressUrl, {
            method: 'POST',
            keepalive,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify({
                position,
                duration: movieVideo.duration,
            }),
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(`Progress save failed (${response.status}).`);
                }

                lastSavedPosition = position;
                if (progressStatus) {
                    progressStatus.textContent = 'Your place is saved.';
                }

                return true;
            })
            .catch((error) => {
                console.error(error);
                if (progressStatus) {
                    progressStatus.textContent = 'Your place could not be saved. Check your connection.';
                }

                return false;
            })
            .finally(() => {
                pendingSave = null;
            });

        return pendingSave;
    };

    document.querySelector('#movie-play-toggle')?.addEventListener('click', playOrPauseMovie);
    document.querySelector('#movie-center-play')?.addEventListener('click', playOrPauseMovie);
    document.querySelector('#movie-tap-backward')?.addEventListener('click', () => seekMovieBy(-10));
    document.querySelector('#movie-tap-forward')?.addEventListener('click', () => seekMovieBy(10));
    movieSeek?.addEventListener('input', () => {
        if (Number.isFinite(movieVideo.duration) && movieVideo.duration > 0) {
            movieVideo.currentTime = (Number(movieSeek.value) / Number(movieSeek.max)) * movieVideo.duration;
            updateMovieTime();
        }
        showMovieControls();
    });
    movieSeek?.addEventListener('change', () => void saveMovieProgress(false, true));
    movieVolume?.addEventListener('input', () => {
        movieVideo.volume = Number(movieVolume.value);
        movieVideo.muted = movieVideo.volume === 0;
        updateMovieVolume();
        showMovieControls();
    });
    movieMuteToggle?.addEventListener('click', () => {
        if (movieVideo.muted || movieVideo.volume === 0) {
            movieVideo.muted = false;
            if (movieVideo.volume === 0) {
                movieVideo.volume = 0.5;
            }
        } else {
            movieVideo.muted = true;
        }
        updateMovieVolume();
    });
    movieBrightnessToggle?.addEventListener('click', () => {
        setMovieBrightnessPopoverOpen(movieBrightnessPopover?.hidden ?? true);
    });
    movieBrightnessSlider?.addEventListener('input', () => {
        updateMovieBrightness();
        showMovieControls();
    });
    document.addEventListener('pointerdown', (event) => {
        if (
            movieBrightnessPopover
            && !movieBrightnessPopover.hidden
            && event.target instanceof Node
            && !movieBrightnessControl?.contains(event.target)
        ) {
            setMovieBrightnessPopoverOpen(false);
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && movieBrightnessPopover && !movieBrightnessPopover.hidden) {
            setMovieBrightnessPopoverOpen(false);
            movieBrightnessToggle?.focus();
        }
    });
    movieSpeed?.addEventListener('change', () => {
        movieVideo.playbackRate = Number(movieSpeed.value);
        showMovieControls();
    });
    movieFullscreenToggle?.addEventListener('click', toggleMovieFullscreen);
    document.addEventListener('fullscreenchange', () => {
        const isFullscreen = document.fullscreenElement === movieFrame;
        movieFullscreenToggle?.setAttribute('aria-label', isFullscreen ? 'Exit fullscreen' : 'Enter fullscreen');
    });
    movieFrame?.addEventListener('pointerenter', () => showMovieControls());
    movieFrame?.addEventListener('pointermove', () => showMovieControls());
    movieFrame?.addEventListener('pointerleave', (event) => {
        if ((event.pointerType === 'mouse' || event.pointerType === 'pen') && !movieVideo.paused) {
            if (document.activeElement?.matches(':focus-visible')) {
                return;
            }
            window.clearTimeout(movieHideControlsTimer);
            movieFrame.classList.add('controls-hidden');
        }
    });
    movieVideo.addEventListener('click', playOrPauseMovie);

    document.addEventListener('keydown', (event) => {
        if (event.altKey || event.ctrlKey || event.metaKey || event.target.closest?.('input, select, textarea, [contenteditable="true"]')) {
            return;
        }
        const key = event.key.toLowerCase();
        if (event.code === 'Space' || key === 'k') {
            event.preventDefault();
            playOrPauseMovie();
        } else if (key === 'arrowleft') {
            event.preventDefault();
            seekMovieBy(-10);
        } else if (key === 'arrowright') {
            event.preventDefault();
            seekMovieBy(10);
        } else if (key === 'm') {
            movieVideo.muted = !movieVideo.muted;
            updateMovieVolume();
        } else if (key === 'f') {
            toggleMovieFullscreen();
        }
        showMovieControls();
    });

    movieVideo.addEventListener('loadedmetadata', () => {
        if (resumeAt > 3 && resumeAt < movieVideo.duration - 3) {
            movieVideo.currentTime = resumeAt;
        }
        updateMovieTime();
        updateMovieVolume();
        updateMovieBrightness();
        updateMoviePlaybackState();
        if (movieLoading) {
            movieLoading.hidden = true;
        }
    });
    movieVideo.addEventListener('canplay', () => {
        if (movieLoading) {
            movieLoading.hidden = true;
        }
    });
    movieVideo.addEventListener('loadeddata', () => {
        if (movieLoading) {
            movieLoading.hidden = true;
        }
    });
    movieVideo.addEventListener('playing', () => {
        if (movieLoading) {
            movieLoading.hidden = true;
        }
    });
    if (movieVideo.readyState >= HTMLMediaElement.HAVE_FUTURE_DATA && movieLoading) {
        movieLoading.hidden = true;
    }
    movieVideo.addEventListener('waiting', () => {
        if (movieLoading && movieVideo.currentTime > 0 && movieVideo.readyState < HTMLMediaElement.HAVE_FUTURE_DATA) {
            movieLoading.textContent = 'Buffering movie…';
            movieLoading.hidden = false;
        }
    });
    movieVideo.addEventListener('error', () => {
        if (movieLoading) {
            const code = movieVideo.error?.code;
            movieLoading.textContent = typeof MediaError !== 'undefined' && code === MediaError.MEDIA_ERR_DECODE
                ? 'This MP4 uses a codec this browser cannot decode.'
                : 'This video could not be loaded. Check the file and try again.';
            movieLoading.hidden = false;
        }
        showMovieControls(false);
    });
    movieVideo.addEventListener('stalled', () => {
        if (movieLoading && movieVideo.readyState < 2) {
            movieLoading.textContent = 'Still waiting for the movie. Checking file compatibility…';
            movieLoading.hidden = false;
        }
    });

    window.setTimeout(() => {
        if (!movieLoading || movieLoading.hidden || movieVideo.readyState >= 2) {
            return;
        }

        const source = movieVideo.currentSrc || movieVideo.querySelector('source')?.src;
        if (!source) {
            movieLoading.textContent = 'The movie source is missing.';
            return;
        }

        fetch(source, {
            method: 'GET',
            headers: {
                Range: 'bytes=0-65535',
                Accept: 'video/mp4',
            },
            cache: 'no-store',
            credentials: 'same-origin',
            signal: AbortSignal.timeout ? AbortSignal.timeout(15000) : undefined,
        }).then((response) => {
            if (!response.ok && response.status !== 206) {
                movieLoading.textContent = `Movie stream returned HTTP ${response.status}.`;
                return;
            }

            const contentRange = response.headers.get('Content-Range');
            const acceptRanges = response.headers.get('Accept-Ranges');
            if (response.status === 206 && contentRange && acceptRanges === 'bytes') {
                movieLoading.textContent = 'The MP4 stream is reachable. This browser may not support the movie codec.';
                return;
            }

            movieLoading.textContent = 'The server did not return a valid MP4 byte range.';
        }).catch((error) => {
            movieLoading.textContent = error.name === 'TimeoutError'
                ? 'The movie range request timed out on the server.'
                : 'The movie stream could not be reached.';
        });
    }, 10000);
    movieVideo.addEventListener('timeupdate', () => {
        updateMovieTime();
        void saveMovieProgress();
    });
    movieVideo.addEventListener('play', updateMoviePlaybackState);
    movieVideo.addEventListener('playing', () => {
        if (movieLoading) {
            movieLoading.hidden = true;
        }
        updateMoviePlaybackState();
        showMovieControls();
    });
    movieVideo.addEventListener('durationchange', updateMovieTime);
    movieVideo.addEventListener('volumechange', updateMovieVolume);
    movieVideo.addEventListener('pause', () => {
        updateMoviePlaybackState();
        showMovieControls(false);
        if (!movieVideo.ended) {
            saveMovieProgress(false, true);
        }
    });
    movieVideo.addEventListener('ended', () => saveMovieProgress(false, true));
    window.addEventListener('pagehide', () => saveMovieProgress(true, true));
}

document.querySelectorAll('[data-series-upload], [data-movie-upload]').forEach((panel) => {
    const isMovieUpload = panel.hasAttribute('data-movie-upload');
    const isSeriesUpload = panel.hasAttribute('data-series-upload');
    const uploadLabel = isMovieUpload ? 'movies' : 'episodes';
    const movieForm = panel.querySelector('[data-movie-upload-form]');
    const movieTitleInput = movieForm?.querySelector('[name="title"]');
    const movieDescriptionInput = movieForm?.querySelector('[name="description"]');
    const posterInput = movieForm?.querySelector('[name="poster"]');
    const seriesSelect = panel.querySelector('[data-series-select]');
    const fileInput = panel.querySelector('[data-upload-files]');
    const dropzone = panel.querySelector('[data-upload-dropzone]');
    const fileList = panel.querySelector('[data-upload-file-list]');
    const summary = panel.querySelector('[data-upload-summary]');
    const helpText = panel.querySelector('[data-upload-help]');
    const startButton = panel.querySelector('[data-upload-start]');
    const clearButton = panel.querySelector('[data-upload-clear]');
    const overall = panel.querySelector('[data-upload-overall]');
    const progressLabel = panel.querySelector('[data-upload-progress-label]');
    const progressValue = panel.querySelector('[data-upload-progress-value]');
    const progressBar = panel.querySelector('[data-upload-progress-bar]');
    const refreshButton = panel.querySelector('[data-upload-refresh]');
    const maxFileSize = Number(panel.dataset.maxFileSize) || 500_000 * 1024;
    const maxConcurrentUploads = Number(panel.dataset.uploadConcurrency) || 2;
    const uploadSessionUrl = panel.dataset.uploadSessionUrl;
    const uploadChunkSize = Number(panel.dataset.uploadChunkSize) || 4 * 1024 * 1024;
    const movieSessionStorageKey = 'friends-tv:movie-upload-session';
    const episodeSessionStorageKey = 'friends-tv:series-episode-upload-sessions';
    const defaultHelpText = isMovieUpload
        ? 'Movies upload in small private chunks. If interrupted, select the same file again to resume; chunking improves reliability, not internet speed.'
        : 'Episodes upload one at a time in small private chunks. If interrupted, reselect the same file and episode details to resume.';
    let items = [];
    let running = false;
    let cursor = 0;
    let activeUploads = 0;
    let posterError = null;

    const formatSize = (bytes) => {
        if (bytes >= 1024 * 1024) {
            return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
        }

        return `${Math.max(1, Math.round(bytes / 1024))} KB`;
    };

    const updateProgress = () => {
        const validItems = items.filter((item) => item.state !== 'invalid');
        const totalBytes = validItems.reduce((sum, item) => sum + item.file.size, 0);
        const transferredBytes = validItems.reduce((sum, item) => sum + item.transferred, 0);
        const percentage = totalBytes > 0 ? Math.min(100, Math.round(transferredBytes / totalBytes * 100)) : 0;
        const processedCount = items.filter((item) => ['complete', 'warning', 'failed', 'invalid'].includes(item.state)).length;

        progressLabel.textContent = `${processedCount} of ${items.length} files processed`;
        progressValue.textContent = `${percentage}%`;
        progressBar.style.width = `${percentage}%`;
    };

    const setStatus = (item, message, state) => {
        item.state = state;
        item.status.textContent = message;
        item.row.dataset.state = state;
        const percentage = item.file.size > 0 ? Math.min(100, Math.round(item.transferred / item.file.size * 100)) : 0;
        item.progressBar.style.width = `${percentage}%`;
        item.progress.setAttribute('aria-valuenow', String(percentage));
        updateProgress();
    };

    const updateMovieDetails = (item) => {
        if (item.fileError || ['complete', 'warning'].includes(item.state)) {
            return;
        }

        if (posterError) {
            setStatus(item, posterError, 'invalid');
            updateQueueControls();

            return;
        }

        const hasTitle = movieTitleInput.value.trim() !== '';
        const hasDescription = movieDescriptionInput.value.trim() !== '';

        setStatus(
            item,
            hasTitle && hasDescription ? 'Ready to upload' : 'Add a title and description',
            hasTitle && hasDescription ? 'ready' : 'needs-details',
        );
        updateQueueControls();
    };

    const updateSeasonOptions = (item) => {
        const previousSeason = item.seasonInput.value;
        const option = seriesSelect.selectedOptions[0];
        const seasonCount = Number(option?.dataset.seasonCount || 0);
        item.seasonInput.replaceChildren(new Option('Choose season', ''));

        for (let season = 1; season <= seasonCount; season += 1) {
            item.seasonInput.add(new Option(`Season ${String(season).padStart(2, '0')}`, String(season)));
        }

        if (Number(previousSeason) <= seasonCount) {
            item.seasonInput.value = previousSeason;
        }
    };

    const episodeDetails = (item) => ({
        seriesId: Number(seriesSelect.value),
        seasonNumber: Number(item.seasonInput.value),
        episodeNumber: Number(item.episodeInput.value),
    });

    const sameEpisodeDetails = (first, second) => (
        first?.seriesId === second.seriesId
        && first?.seasonNumber === second.seasonNumber
        && first?.episodeNumber === second.episodeNumber
    );

    const updateSeriesEpisodeDetails = () => {
        if (!isSeriesUpload) {
            return;
        }

        items.forEach((item) => {
            if (item.fileError || ['complete', 'warning'].includes(item.state)) {
                return;
            }

            const seasonNumber = Number(item.seasonInput.value);
            const episodeNumber = Number(item.episodeInput.value);

            if (!seriesSelect.value || !seasonNumber || !episodeNumber) {
                setStatus(item, 'Choose a series, season, and episode number', 'needs-details');

                return;
            }

            if (!Number.isInteger(episodeNumber) || episodeNumber < 1 || episodeNumber > 99) {
                setStatus(item, 'Enter a whole episode number between 1 and 99', 'invalid');

                return;
            }

            const isDuplicate = items.some((candidate) => (
                candidate !== item
                && !candidate.fileError
                && Number(candidate.seasonInput.value) === seasonNumber
                && Number(candidate.episodeInput.value) === episodeNumber
            ));

            const details = episodeDetails(item);

            if (item.uploadId && !sameEpisodeDetails(item.uploadDetails, details)) {
                item.uploadId = null;
                item.uploadDetails = null;
                item.transferred = 0;
            }

            setStatus(
                item,
                isDuplicate ? 'This season and episode are listed more than once' : 'Ready to upload',
                isDuplicate ? 'invalid' : 'ready',
            );

            if (!isDuplicate) {
                void restoreSeriesEpisodeUpload(item);
            }
        });
    };

    const updateQueueControls = () => {
        const readyCount = items.filter((item) => item.state === 'ready').length;
        const retryableCount = items.filter((item) => item.state === 'failed').length;
        const availableCount = readyCount + retryableCount;
        const incompleteMovieDetails = isMovieUpload && items.some((item) => item.state === 'needs-details');
        const incompleteEpisodeDetails = isSeriesUpload && items.some((item) => item.state === 'needs-details');
        let queueHelpText = defaultHelpText;

        summary.textContent = items.length === 0
            ? 'No files selected'
            : `${items.length} file${items.length === 1 ? '' : 's'} selected · ${
                retryableCount > 0
                    ? `${readyCount + retryableCount} ready or retryable`
                    : `${readyCount} ready`
            }`;
        if (incompleteMovieDetails) {
            queueHelpText = 'Enter a title and description for this movie before uploading. A poster is optional.';
        } else if (isSeriesUpload && !seriesSelect.value) {
            queueHelpText = 'Choose the TV series before uploading its episodes.';
        } else if (incompleteEpisodeDetails) {
            queueHelpText = 'Choose a season and episode number for every episode you want to upload.';
        } else if (items.length > 0 && readyCount !== items.length) {
            queueHelpText = 'Files with filename or size issues will not be sent. Review the messages, then select corrected files.';
        }
        helpText.textContent = queueHelpText;
        startButton.disabled = running
            || availableCount === 0
            || (isMovieUpload && items.some((item) => !['ready', 'failed'].includes(item.state)))
            || (isSeriesUpload && (!seriesSelect.value || incompleteEpisodeDetails));
        clearButton.disabled = running || items.length === 0;
    };

    const validateFile = (file, seenFiles) => {
        if (!file.name.toLowerCase().endsWith('.mp4')) {
            return 'Choose a file with the .mp4 extension.';
        }

        if (file.size < 1) {
            return 'Choose a non-empty MP4 file.';
        }

        if (file.size > maxFileSize) {
            return `This file is larger than the 2 GB ${isMovieUpload ? 'movie' : 'episode'} limit.`;
        }

        if (isMovieUpload) {
            const movieFilename = file.name.toLowerCase();
            if (seenFiles.has(movieFilename)) {
                return 'A movie with this filename is listed more than once.';
            }

            seenFiles.add(movieFilename);
        }

        return null;
    };

    const renderQueue = (files) => {
        fileList.replaceChildren();
        const seenFiles = new Set();
        items = files.map((file, index) => {
            const error = validateFile(file, seenFiles);
            const row = document.createElement('li');
            row.className = 'upload-file-row';
            const info = document.createElement('div');
            info.className = 'upload-file-info';
            const name = document.createElement('strong');
            name.textContent = file.name;
            const size = document.createElement('span');
            size.textContent = formatSize(file.size);
            info.append(name, size);

            const status = document.createElement('span');
            status.className = 'upload-file-status';
            status.setAttribute('aria-live', 'polite');
            const progress = document.createElement('span');
            progress.className = 'upload-progress-track upload-file-progress';
            progress.setAttribute('role', 'progressbar');
            progress.setAttribute('aria-label', `Upload progress for ${file.name}`);
            progress.setAttribute('aria-valuemin', '0');
            progress.setAttribute('aria-valuemax', '100');
            progress.setAttribute('aria-valuenow', '0');
            const progressBar = document.createElement('span');
            progress.append(progressBar);
            row.append(info, status, progress);

            let seasonInput = null;
            let episodeInput = null;

            if (isSeriesUpload) {
                const episodeFields = document.createElement('div');
                episodeFields.className = 'episode-upload-fields';

                const seasonLabel = document.createElement('label');
                seasonLabel.className = 'movie-upload-field';
                seasonLabel.htmlFor = `episode-season-${index}`;
                seasonLabel.textContent = 'Season';
                seasonInput = document.createElement('select');
                seasonInput.id = seasonLabel.htmlFor;
                seasonInput.required = true;
                seasonLabel.append(seasonInput);

                const episodeLabel = document.createElement('label');
                episodeLabel.className = 'movie-upload-field';
                episodeLabel.htmlFor = `episode-number-${index}`;
                episodeLabel.textContent = 'Episode number';
                episodeInput = document.createElement('input');
                episodeInput.id = episodeLabel.htmlFor;
                episodeInput.type = 'number';
                episodeInput.min = '1';
                episodeInput.max = '99';
                episodeInput.step = '1';
                episodeInput.required = true;
                episodeInput.placeholder = 'e.g. 1';
                episodeLabel.append(episodeInput);

                episodeFields.append(seasonLabel, episodeLabel);
                row.append(episodeFields);
            }

            fileList.append(row);

            const item = {
                file,
                row,
                status,
                progress,
                progressBar,
                transferred: 0,
                fileError: error,
                seasonInput,
                episodeInput,
                uploadId: null,
                uploadDetails: null,
                restoreKey: null,
                isRestoringUpload: false,
            };
            const initialState = error ? 'invalid' : (isMovieUpload || isSeriesUpload ? 'needs-details' : 'ready');
            const initialStatus = error || (isMovieUpload
                ? 'Add a title and description'
                : isSeriesUpload
                    ? 'Choose a series, season, and episode number'
                    : 'Ready to upload');
            setStatus(item, initialStatus, initialState);

            if (isSeriesUpload) {
                seasonInput.addEventListener('change', () => {
                    updateSeriesEpisodeDetails();
                    updateQueueControls();
                });
                episodeInput.addEventListener('input', () => {
                    updateSeriesEpisodeDetails();
                    updateQueueControls();
                });
            }

            return item;
        });

        if (isSeriesUpload) {
            items.forEach(updateSeasonOptions);
            updateSeriesEpisodeDetails();
        }
        if (isMovieUpload) {
            items.forEach(updateMovieDetails);
            items.forEach((item) => restoreMovieUpload(item));
        }

        overall.hidden = items.length === 0;
        refreshButton.hidden = true;
        if (!running) {
            startButton.textContent = `Upload ${isMovieUpload ? 'movie' : 'episodes'}`;
        }
        updateQueueControls();
        updateProgress();
    };

    const readMovieUploadSession = () => {
        try {
            const value = localStorage.getItem(movieSessionStorageKey);
            return value ? JSON.parse(value) : null;
        } catch {
            return null;
        }
    };

    const saveMovieUploadSession = (item, uploadId) => {
        try {
            localStorage.setItem(movieSessionStorageKey, JSON.stringify({
                uploadId,
                filename: item.file.name,
                fileSize: item.file.size,
                fileLastModified: item.file.lastModified,
            }));
        } catch {
            throw new Error('This browser could not save the resume marker. Enable browser storage before uploading.');
        }
    };

    const clearMovieUploadSession = (uploadId) => {
        const savedSession = readMovieUploadSession();
        if (savedSession?.uploadId === uploadId) {
            try {
                localStorage.removeItem(movieSessionStorageKey);
            } catch {
                helpText.textContent = 'Upload finished. Browser storage could not clear its resume marker.';
            }
        }
    };

    const episodeSessionKey = (item, details = episodeDetails(item)) => JSON.stringify([
        item.file.name,
        item.file.size,
        item.file.lastModified,
        details.seriesId,
        details.seasonNumber,
        details.episodeNumber,
    ]);

    const readEpisodeUploadSessions = () => {
        try {
            const value = localStorage.getItem(episodeSessionStorageKey);
            const sessions = value ? JSON.parse(value) : {};

            return sessions && typeof sessions === 'object' && !Array.isArray(sessions) ? sessions : {};
        } catch {
            return {};
        }
    };

    const readEpisodeUploadSession = (item, details = episodeDetails(item)) => (
        readEpisodeUploadSessions()[episodeSessionKey(item, details)] || null
    );

    const saveEpisodeUploadSession = (item, uploadId, details) => {
        try {
            const sessions = readEpisodeUploadSessions();
            sessions[episodeSessionKey(item, details)] = {
                uploadId,
                filename: item.file.name,
                fileSize: item.file.size,
                fileLastModified: item.file.lastModified,
            };
            localStorage.setItem(episodeSessionStorageKey, JSON.stringify(sessions));
        } catch {
            throw new Error('This browser could not save the episode resume marker. Enable browser storage before uploading.');
        }
    };

    const clearEpisodeUploadSession = (item, uploadId, details = item.uploadDetails || episodeDetails(item)) => {
        try {
            const sessions = readEpisodeUploadSessions();
            const key = episodeSessionKey(item, details);

            if (sessions[key]?.uploadId === uploadId) {
                delete sessions[key];
                localStorage.setItem(episodeSessionStorageKey, JSON.stringify(sessions));
            }
        } catch {
            helpText.textContent = 'Upload finished. Browser storage could not clear its episode resume marker.';
        }
    };

    const uploadSessionPath = (uploadId) => `${uploadSessionUrl}/${encodeURIComponent(uploadId)}`;

    const requestUploadJson = async (url, options = {}) => {
        const headers = new Headers(options.headers || {});
        headers.set('Accept', 'application/json');
        if (options.method && options.method !== 'GET') {
            headers.set('X-CSRF-TOKEN', document.querySelector('meta[name="csrf-token"]').content);
        }

        const response = await fetch(url, {
            ...options,
            headers,
            credentials: 'same-origin',
        });
        let payload = null;
        try {
            payload = await response.json();
        } catch {
            payload = null;
        }

        if (!response.ok) {
            const validationMessage = payload?.errors
                ? Object.values(payload.errors).flat()[0]
                : null;
            const message = validationMessage || payload?.message || (response.status === 413
                ? 'The server rejected this request size. Allow 16 MB request bodies for posters; videos are sent in 4 MB chunks.'
                : `Upload failed (${response.status}).`);
            const error = new Error(message);
            error.status = response.status;
            error.payload = payload;
            throw error;
        }

        return payload;
    };

    const fetchUploadStatus = (uploadId) => requestUploadJson(uploadSessionPath(uploadId), { cache: 'no-store' });

    const episodeUploadLabel = (episode, fallback = 'Episode uploaded') => episode
        ? `${episode.series} · S${String(episode.season).padStart(2, '0')}E${String(episode.number).padStart(2, '0')}`
        : fallback;

    const restoreSeriesEpisodeUpload = async (item) => {
        const details = episodeDetails(item);
        if (
            !details.seriesId
            || !details.seasonNumber
            || !details.episodeNumber
            || item.isRestoringUpload
        ) {
            return;
        }

        const key = episodeSessionKey(item, details);
        if (item.restoreKey === key) {
            return;
        }
        item.restoreKey = key;

        const savedSession = readEpisodeUploadSession(item, details);
        if (
            !savedSession?.uploadId
            || savedSession.filename !== item.file.name
            || Number(savedSession.fileSize) !== item.file.size
            || Number(savedSession.fileLastModified) !== item.file.lastModified
        ) {
            return;
        }

        item.isRestoringUpload = true;
        setStatus(item, 'Checking for an interrupted upload…', 'checking');

        try {
            const status = await fetchUploadStatus(savedSession.uploadId);
            if (!items.includes(item) || !sameEpisodeDetails(episodeDetails(item), details)) {
                return;
            }

            if (
                Number(status.series_id) !== details.seriesId
                || Number(status.season_number) !== details.seasonNumber
                || Number(status.episode_number) !== details.episodeNumber
                || status.filename !== item.file.name
                || Number(status.file_size_bytes) !== item.file.size
                || Number(status.file_last_modified) !== item.file.lastModified
            ) {
                clearEpisodeUploadSession(item, savedSession.uploadId, details);
                setStatus(item, 'The saved upload belongs to different episode details. Start a new upload.', 'ready');
                return;
            }

            item.uploadId = savedSession.uploadId;
            item.uploadDetails = details;
            item.transferred = Number(status.offset) || 0;

            if (status.status === 'complete') {
                clearEpisodeUploadSession(item, savedSession.uploadId, details);
                refreshButton.hidden = false;
                const result = status.result || {};
                const label = episodeUploadLabel(result.episode, status.series_title);
                setStatus(item, result.warning ? `${label} · cover pending` : `${label} · ready`, result.warning ? 'warning' : 'complete');
                if (result.warning) {
                    item.status.title = result.warning;
                }
            } else {
                setStatus(item, item.transferred > 0
                    ? `Ready to resume · ${Math.round(item.transferred / item.file.size * 100)}% saved`
                    : 'Ready to resume this episode', 'ready');
            }
        } catch (error) {
            if (!items.includes(item) || !sameEpisodeDetails(episodeDetails(item), details)) {
                return;
            }

            if (error.status === 404) {
                clearEpisodeUploadSession(item, savedSession.uploadId, details);
                setStatus(item, 'The saved episode upload expired. Start a new upload.', 'ready');
            } else {
                setStatus(item, error.message || 'Could not check the saved episode upload. Try again to resume it.', 'ready');
            }
        } finally {
            item.isRestoringUpload = false;
            updateQueueControls();
            if (items.includes(item) && !sameEpisodeDetails(episodeDetails(item), details)) {
                void restoreSeriesEpisodeUpload(item);
            }
        }
    };

    const restoreMovieUpload = async (item) => {
        const savedSession = readMovieUploadSession();
        if (
            !savedSession?.uploadId
            || savedSession.filename !== item.file.name
            || Number(savedSession.fileSize) !== item.file.size
            || Number(savedSession.fileLastModified) !== item.file.lastModified
        ) {
            return;
        }

        setStatus(item, 'Checking for an interrupted upload…', 'checking');
        try {
            const status = await fetchUploadStatus(savedSession.uploadId);
            if (!items.includes(item)) {
                return;
            }

            item.uploadId = savedSession.uploadId;
            movieTitleInput.value = status.title;
            movieDescriptionInput.value = status.description;
            item.transferred = Number(status.offset) || 0;

            if (status.status === 'complete') {
                clearMovieUploadSession(savedSession.uploadId);
                refreshButton.hidden = false;
                const result = status.result || {};
                const label = result.movie?.title || status.title;
                setStatus(item, result.warning ? `${label} · cover pending` : `${label} · ready`, result.warning ? 'warning' : 'complete');
                if (result.warning) {
                    item.status.title = result.warning;
                }
            } else {
                setStatus(item, item.transferred > 0
                    ? `Ready to resume · ${Math.round(item.transferred / item.file.size * 100)}% saved`
                    : 'Ready to resume this upload', 'ready');
            }

            updateQueueControls();
        } catch (error) {
            if (!items.includes(item)) {
                return;
            }

            if (error.status === 404) {
                clearMovieUploadSession(savedSession.uploadId);
                updateMovieDetails(item);
                return;
            }

            setStatus(item, error.message || 'Could not check the saved upload. Check your connection and retry.', 'failed');
            updateQueueControls();
        }
    };

    const beginMovieUpload = async (item) => {
        let uploadId = item.uploadId || null;

        if (!uploadId) {
            const savedSession = readMovieUploadSession();
            if (
                savedSession?.uploadId
                && savedSession.filename === item.file.name
                && Number(savedSession.fileSize) === item.file.size
                && Number(savedSession.fileLastModified) === item.file.lastModified
            ) {
                uploadId = savedSession.uploadId;
            }
        }

        if (uploadId) {
            try {
                const status = await fetchUploadStatus(uploadId);
                item.uploadId = uploadId;
                movieTitleInput.value = status.title;
                movieDescriptionInput.value = status.description;
                helpText.textContent = 'Resuming with the title, description, and poster saved when this upload began.';
                return status;
            } catch (error) {
                if (error.status !== 404) {
                    throw error;
                }
                clearMovieUploadSession(uploadId);
                item.uploadId = null;
            }
        }

        uploadId = typeof crypto.randomUUID === 'function'
            ? crypto.randomUUID()
            : createUploadId();
        item.uploadId = uploadId;
        saveMovieUploadSession(item, uploadId);

        const body = new FormData();
        body.append('upload_id', uploadId);
        body.append('title', movieTitleInput.value.trim());
        body.append('description', movieDescriptionInput.value.trim());
        body.append('filename', item.file.name);
        body.append('file_size_bytes', String(item.file.size));
        body.append('file_last_modified', String(item.file.lastModified));
        if (posterInput.files?.[0]) {
            body.append('poster', posterInput.files[0]);
        }

        return requestUploadJson(uploadSessionUrl, { method: 'POST', body });
    };

    const uploadChunk = (item, uploadId, start, end) => new Promise((resolve, reject) => {
        const request = new XMLHttpRequest();
        const chunk = item.file.slice(start, end);
        const body = new FormData();
        body.append('chunk', chunk, item.file.name);
        request.open('POST', uploadSessionPath(uploadId));
        request.setRequestHeader('Accept', 'application/json');
        request.setRequestHeader('X-CSRF-TOKEN', document.querySelector('meta[name="csrf-token"]').content);
        request.setRequestHeader('Content-Range', `bytes ${start}-${end - 1}/${item.file.size}`);
        request.upload.addEventListener('progress', (event) => {
            if (event.lengthComputable) {
                item.transferred = Math.min(item.file.size, start + Math.min(chunk.size, event.loaded));
                setStatus(item, `Uploading · ${Math.round(item.transferred / item.file.size * 100)}%`, 'uploading');
            }
        });
        request.addEventListener('load', () => {
            let payload = null;
            try {
                payload = JSON.parse(request.responseText);
            } catch {
                payload = null;
            }

            if (request.status >= 200 && request.status < 300) {
                const offset = Number(payload?.offset);
                if (Number.isInteger(offset)) {
                    resolve(offset);
                    return;
                }

                reject(new Error('The server returned an invalid upload offset.'));
                return;
            }

            if (request.status === 409 && Number.isInteger(payload?.offset)) {
                resolve(payload.offset);
                return;
            }

            const error = new Error(payload?.message || `Chunk upload failed (${request.status || 'network error'}).`);
            error.status = request.status;
            error.payload = payload;
            reject(error);
        });
        request.addEventListener('error', () => reject(new Error('Chunk upload interrupted.')));
        request.addEventListener('abort', () => reject(new Error('Chunk upload interrupted.')));
        request.send(body);
    });

    const sleep = (duration) => new Promise((resolve) => window.setTimeout(resolve, duration));

    const createUploadId = () => {
        const bytes = new Uint8Array(16);
        crypto.getRandomValues(bytes);
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const value = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');

        return `${value.slice(0, 8)}-${value.slice(8, 12)}-${value.slice(12, 16)}-${value.slice(16, 20)}-${value.slice(20)}`;
    };

    const uploadMovie = async (item) => {
        let status = await beginMovieUpload(item);
        if (status.status === 'complete') {
            completeUpload(item, status.result || {}, status.title);

            return;
        }

        status = await uploadRemainingChunks(item, item.uploadId, status, 'movie');
        if (status.status === 'complete') {
            completeUpload(item, status.result || {}, status.title);

            return;
        }

        setStatus(item, 'Finalizing movie in your private library…', 'uploading');
        const result = await requestUploadJson(`${uploadSessionPath(item.uploadId)}/complete`, { method: 'POST' });
        completeUpload(item, result, status.title);
    };

    const beginSeriesEpisodeUpload = async (item) => {
        const details = episodeDetails(item);
        const savedSession = readEpisodeUploadSession(item, details);
        const canResumeCurrentSession = item.uploadId && sameEpisodeDetails(item.uploadDetails, details);
        const uploadId = canResumeCurrentSession
            ? item.uploadId
            : savedSession?.uploadId || createUploadId();

        item.uploadId = uploadId;
        item.uploadDetails = details;
        saveEpisodeUploadSession(item, uploadId, details);

        const body = new FormData();
        body.append('upload_id', uploadId);
        body.append('series_id', String(details.seriesId));
        body.append('season_number', String(details.seasonNumber));
        body.append('episode_number', String(details.episodeNumber));
        body.append('filename', item.file.name);
        body.append('file_size_bytes', String(item.file.size));
        body.append('file_last_modified', String(item.file.lastModified));

        return requestUploadJson(uploadSessionUrl, { method: 'POST', body });
    };

    const uploadRemainingChunks = async (item, uploadId, status, mediaLabel) => {
        let offset = Number(status.offset) || 0;
        item.transferred = offset;

        while (offset < item.file.size) {
            const end = Math.min(item.file.size, offset + uploadChunkSize);
            let nextOffset = offset;

            for (let attempt = 0; attempt < 4; attempt += 1) {
                try {
                    nextOffset = await uploadChunk(item, uploadId, offset, end);
                    if (nextOffset > offset) {
                        break;
                    }
                    throw new Error('The server has not advanced the saved upload offset.');
                } catch (error) {
                    try {
                        status = await fetchUploadStatus(uploadId);
                        if (status.status === 'complete') {
                            nextOffset = item.file.size;
                            break;
                        }
                        const serverOffset = Number(status.offset) || 0;
                        if (serverOffset !== offset) {
                            nextOffset = serverOffset;
                            break;
                        }
                    } catch (statusError) {
                        if (statusError.status === 404) {
                            throw statusError;
                        }
                    }

                    if (attempt === 3) {
                        throw error;
                    }
                    setStatus(item, `Connection interrupted · retrying chunk ${attempt + 1}/3`, 'uploading');
                    await sleep(500 * (2 ** attempt));
                }
            }

            if (nextOffset < offset || nextOffset > item.file.size) {
                throw new Error(`The server returned an invalid ${mediaLabel} upload offset.`);
            }

            offset = nextOffset;
            item.transferred = offset;
            if (offset < item.file.size) {
                setStatus(item, `Uploading · ${Math.round(offset / item.file.size * 100)}%`, 'uploading');
            }
        }

        return fetchUploadStatus(uploadId);
    };

    const completeUpload = (item, result, fallbackLabel) => {
        if (isMovieUpload) {
            clearMovieUploadSession(item.uploadId);
        } else {
            clearEpisodeUploadSession(item, item.uploadId);
        }

        const label = isMovieUpload
            ? result.movie?.title || fallbackLabel || 'Uploaded'
            : episodeUploadLabel(result.episode, fallbackLabel);
        setStatus(item, result.warning ? `${label} · cover pending` : `${label} · ready`, result.warning ? 'warning' : 'complete');
        if (result.warning) {
            item.status.title = result.warning;
        }
        refreshButton.hidden = false;
    };

    const uploadSeriesEpisode = async (item) => {
        let status = await beginSeriesEpisodeUpload(item);
        if (status.status === 'complete') {
            completeUpload(item, status.result || {}, status.series_title);

            return;
        }

        status = await uploadRemainingChunks(item, item.uploadId, status, 'episode');
        if (status.status === 'complete') {
            completeUpload(item, status.result || {}, status.series_title);

            return;
        }

        setStatus(item, 'Finalizing episode in your private library…', 'uploading');
        const result = await requestUploadJson(`${uploadSessionPath(item.uploadId)}/complete`, { method: 'POST' });
        completeUpload(item, result, status.series_title);
    };

    const upload = (item) => {
        if (isMovieUpload) {
            return uploadMovie(item).catch((error) => {
                setStatus(item, error.message || 'Upload failed. Your saved chunks can be resumed by selecting the same file again.', 'failed');
            });
        }

        if (isSeriesUpload) {
            return uploadSeriesEpisode(item).catch((error) => {
                setStatus(item, error.message || 'Episode upload failed. Retry to resume the saved chunks.', 'failed');
            });
        }

        return Promise.resolve();
    };

    const finishQueue = () => {
        running = false;
        const needsAttention = items.some((item) => ['failed', 'invalid', 'needs-details', 'warning'].includes(item.state));
        const uploadedCount = items.filter((item) => ['complete', 'warning'].includes(item.state)).length;
        startButton.textContent = needsAttention
            ? (items.some((item) => item.state === 'failed')
                ? (isMovieUpload ? 'Retry / resume movie' : 'Retry / resume episodes')
                : 'Review upload results')
            : 'Uploads complete';
        clearButton.disabled = false;
        fileInput.disabled = false;
        if (movieForm) {
            movieForm.querySelectorAll('input, textarea').forEach((input) => {
                input.disabled = false;
            });
        }
        if (seriesSelect) {
            seriesSelect.disabled = false;
        }
        dropzone.classList.remove('is-uploading');
        helpText.textContent = needsAttention
            ? 'Some files need attention. Correct movie details or resolve the listed file and server issues, then retry or clear the queue.'
            : `All selected ${uploadLabel} are in your private library. Refresh to see the updated library.`;
        items.forEach((item) => {
            if (item.seasonInput && !['complete', 'warning'].includes(item.state)) {
                item.seasonInput.disabled = false;
                item.episodeInput.disabled = false;
            }
        });
        refreshButton.hidden = uploadedCount === 0;
        updateQueueControls();
        updateProgress();
    };

    const pumpQueue = () => {
        while (running && activeUploads < maxConcurrentUploads && cursor < items.length) {
            const item = items[cursor];
            cursor += 1;
            if (item.state !== 'ready' && item.state !== 'failed') {
                continue;
            }

            activeUploads += 1;
            upload(item).finally(() => {
                activeUploads -= 1;
                if (cursor >= items.length && activeUploads === 0) {
                    finishQueue();
                } else {
                    pumpQueue();
                }
            });
        }

        if (running && cursor >= items.length && activeUploads === 0) {
            finishQueue();
        }
    };

    fileInput.addEventListener('change', () => renderQueue(Array.from(fileInput.files || [])));
    if (movieForm) {
        const updateMovieQueue = () => items.forEach(updateMovieDetails);
        movieTitleInput.addEventListener('input', updateMovieQueue);
        movieDescriptionInput.addEventListener('input', updateMovieQueue);
        posterInput.addEventListener('change', () => {
            const poster = posterInput.files?.[0];
            posterError = null;

            if (poster && !/\.(jpe?g|png|webp)$/i.test(poster.name)) {
                posterError = 'Choose a JPG, PNG, or WebP poster.';
            } else if (poster && poster.size > 10 * 1024 * 1024) {
                posterError = 'Movie posters must be 10 MB or smaller.';
            }

            updateMovieQueue();
            if (posterError && items.length === 0) {
                helpText.textContent = posterError;
            }
        });
    }
    if (seriesSelect) {
        seriesSelect.addEventListener('change', () => {
            items.forEach(updateSeasonOptions);
            updateSeriesEpisodeDetails();
            updateQueueControls();
        });
    }

    const startUpload = (event) => {
        event?.preventDefault();
        if (
            running
            || !items.some((item) => ['ready', 'failed'].includes(item.state))
            || ((isMovieUpload || isSeriesUpload) && items.some((item) => !['ready', 'failed', 'complete', 'warning', 'invalid'].includes(item.state)))
            || (isSeriesUpload && (!seriesSelect.value || items.some((item) => item.state === 'needs-details')))
        ) {
            return;
        }

        if (isMovieUpload) {
            movieTitleInput.disabled = true;
            movieDescriptionInput.disabled = true;
            posterInput.disabled = true;
        }

        running = true;
        cursor = 0;
        activeUploads = 0;
        fileInput.disabled = true;
        if (seriesSelect) {
            seriesSelect.disabled = true;
        }
        startButton.disabled = true;
        startButton.textContent = 'Uploading…';
        clearButton.disabled = true;
        dropzone.classList.add('is-uploading');
        items.forEach((item) => {
            if (item.state === 'ready' || item.state === 'failed') {
                if (!item.uploadId) {
                    item.transferred = 0;
                }
                if (item.seasonInput) {
                    item.seasonInput.disabled = true;
                    item.episodeInput.disabled = true;
                }
                setStatus(item, item.transferred > 0 ? 'Resuming saved chunks…' : 'Waiting in queue', 'ready');
            }
        });
        pumpQueue();
    };
    if (movieForm) {
        movieForm.addEventListener('submit', startUpload);
    } else {
        startButton.addEventListener('click', startUpload);
    }
    clearButton.addEventListener('click', () => {
        if (!running) {
            fileInput.value = '';
            if (movieForm) {
                movieForm.reset();
                posterError = null;
            }
            renderQueue([]);
            helpText.textContent = defaultHelpText;
        }
    });
    refreshButton.addEventListener('click', () => window.location.reload());
    dropzone.addEventListener('click', (event) => {
        if (!running && !event.target.closest('label, input')) {
            fileInput.click();
        }
    });
    dropzone.addEventListener('keydown', (event) => {
        if (!running && (event.key === 'Enter' || event.key === ' ')) {
            event.preventDefault();
            fileInput.click();
        }
    });
    dropzone.addEventListener('dragover', (event) => {
        event.preventDefault();
        if (!running) {
            dropzone.classList.add('is-dragging');
        }
    });
    dropzone.addEventListener('dragleave', (event) => {
        if (!dropzone.contains(event.relatedTarget)) {
            dropzone.classList.remove('is-dragging');
        }
    });
    dropzone.addEventListener('drop', (event) => {
        event.preventDefault();
        dropzone.classList.remove('is-dragging');
        if (!running && event.dataTransfer?.files.length) {
            if (isMovieUpload && event.dataTransfer.files.length > 1) {
                fileList.replaceChildren();
                items = [];
                overall.hidden = true;
                summary.textContent = 'Choose one movie at a time';
                helpText.textContent = 'Upload one movie MP4 at a time so each file gets its own title, description, and poster.';
                updateQueueControls();

                return;
            }

            fileInput.files = event.dataTransfer.files;
            renderQueue(Array.from(fileInput.files));
        }
    });
    updateQueueControls();
});

const studioTabs = document.querySelector('[data-studio-tabs]');
if (studioTabs) {
    const tabButtons = [...studioTabs.querySelectorAll('[data-studio-tab]')];
    const tabPanels = [...studioTabs.querySelectorAll('[data-studio-panel]')];
    const tabNames = tabButtons.map((button) => button.dataset.studioTab);

    const activateStudioTab = (tabName, shouldFocus = false) => {
        if (!tabNames.includes(tabName)) {
            return;
        }

        for (const button of tabButtons) {
            const isSelected = button.dataset.studioTab === tabName;
            button.setAttribute('aria-selected', String(isSelected));
            button.tabIndex = isSelected ? 0 : -1;

            if (isSelected && shouldFocus) {
                button.focus();
            }
        }

        for (const panel of tabPanels) {
            panel.hidden = panel.dataset.studioPanel !== tabName;
        }

        const url = new URL(window.location.href);
        url.searchParams.set('tab', tabName);
        window.history.replaceState(null, '', url);
    };

    for (const [index, button] of tabButtons.entries()) {
        button.addEventListener('click', () => activateStudioTab(button.dataset.studioTab));
        button.addEventListener('keydown', (event) => {
            let nextIndex = index;
            if (event.key === 'ArrowRight') {
                nextIndex = (index + 1) % tabButtons.length;
            } else if (event.key === 'ArrowLeft') {
                nextIndex = (index - 1 + tabButtons.length) % tabButtons.length;
            } else if (event.key === 'Home') {
                nextIndex = 0;
            } else if (event.key === 'End') {
                nextIndex = tabButtons.length - 1;
            } else {
                return;
            }

            event.preventDefault();
            activateStudioTab(tabButtons[nextIndex].dataset.studioTab, true);
        });
    }

    const requestedTab = new URLSearchParams(window.location.search).get('tab') || 'find';
    activateStudioTab(requestedTab);
}

const librarySearchForm = document.querySelector('[data-live-search]');
const librarySearchInput = librarySearchForm?.querySelector('input[name="q"]');
let libraryResults = document.querySelector('[data-library-results]');
let libraryFilterTabs = document.querySelector('.library-filter-tabs');
const librarySearchFeedback = document.querySelector('[data-search-feedback]');

if (
    librarySearchForm instanceof HTMLFormElement
    && librarySearchInput instanceof HTMLInputElement
    && libraryResults instanceof HTMLElement
    && librarySearchFeedback instanceof HTMLElement
) {
    let searchTimeout;
    let isComposing = false;
    let activeSearchController = null;
    let searchRequestNumber = 0;

    const focusLibrarySearch = () => {
        librarySearchInput.focus({ preventScroll: true });
        librarySearchInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
    };

    if (window.location.hash === '#movie-search') {
        focusLibrarySearch();
    }

    const homeSearchShortcut = document.querySelector('[data-home-search-shortcut]');
    if (homeSearchShortcut instanceof HTMLAnchorElement) {
        homeSearchShortcut.addEventListener('click', (event) => {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }

            const destination = new URL(homeSearchShortcut.href);
            const current = new URL(window.location.href);
            if (destination.pathname !== current.pathname || destination.search !== current.search) {
                return;
            }

            event.preventDefault();
            window.history.replaceState(
                window.history.state,
                '',
                `${destination.pathname}${destination.search}${destination.hash}`,
            );
            focusLibrarySearch();
        });
    }

    const updateLibrarySearch = async () => {
        window.clearTimeout(searchTimeout);
        const query = librarySearchInput.value.trim();

        if (query === (librarySearchForm.dataset.currentQuery || '').trim()) {
            activeSearchController?.abort();
            activeSearchController = null;
            searchRequestNumber += 1;
            librarySearchFeedback.textContent = '';
            librarySearchFeedback.classList.add('sr-only');
            librarySearchFeedback.classList.remove('is-error');

            return;
        }

        activeSearchController?.abort();
        const controller = new AbortController();
        activeSearchController = controller;
        const requestNumber = ++searchRequestNumber;
        const requestUrl = new URL(librarySearchForm.action, window.location.href);
        const parameters = new URLSearchParams();

        new FormData(librarySearchForm).forEach((value, key) => {
            if (typeof value === 'string' && value !== '') {
                parameters.set(key, value);
            }
        });

        if (query === '') {
            parameters.delete('q');
        } else {
            parameters.set('q', query);
        }

        if (parameters.get('type') === 'all') {
            parameters.delete('type');
        }

        requestUrl.search = parameters.toString();
        librarySearchFeedback.classList.add('sr-only');
        librarySearchFeedback.classList.remove('is-error');
        librarySearchFeedback.textContent = librarySearchForm.matches('.home-library-search')
            ? 'Searching Friends Library…'
            : 'Searching your library…';

        try {
            const response = await fetch(requestUrl, {
                headers: {
                    Accept: 'text/html',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                signal: controller.signal,
            });

            if (!response.ok) {
                throw new Error(`Library search failed (${response.status}).`);
            }

            const responseDocument = new DOMParser().parseFromString(await response.text(), 'text/html');
            const nextResults = responseDocument.querySelector('[data-library-results]');
            const nextFilterTabs = responseDocument.querySelector('.library-filter-tabs');
            const nextSearchForm = responseDocument.querySelector('[data-live-search]');

            if (
                !nextResults
                || !nextSearchForm
                || (libraryFilterTabs && !nextFilterTabs)
                || requestNumber !== searchRequestNumber
            ) {
                throw new Error('The library search response was incomplete.');
            }

            libraryResults.replaceWith(nextResults);
            libraryResults = nextResults;

            if (libraryFilterTabs && nextFilterTabs) {
                libraryFilterTabs.replaceWith(nextFilterTabs);
                libraryFilterTabs = nextFilterTabs;
            }

            const currentLibraryCount = document.querySelector('[data-library-count]');
            const nextLibraryCount = responseDocument.querySelector('[data-library-count]');

            if (currentLibraryCount && nextLibraryCount) {
                currentLibraryCount.textContent = nextLibraryCount.textContent;
            }

            const currentClearLink = librarySearchForm.querySelector('.clear-search');
            const nextClearLink = nextSearchForm.querySelector('.clear-search');

            if (currentClearLink && nextClearLink) {
                currentClearLink.replaceWith(nextClearLink);
            } else if (currentClearLink) {
                currentClearLink.remove();
            } else if (nextClearLink) {
                librarySearchForm.append(nextClearLink);
            }

            librarySearchForm.dataset.currentQuery = query;
            window.history.replaceState(window.history.state, '', `${requestUrl.pathname}${requestUrl.search}`);
            librarySearchFeedback.textContent = libraryResults.querySelector('.movie-grid > *')
                ? 'Library search results updated.'
                : 'No matches in your library.';
        } catch (error) {
            if (error.name === 'AbortError' || requestNumber !== searchRequestNumber) {
                return;
            }

            librarySearchFeedback.classList.remove('sr-only');
            librarySearchFeedback.classList.add('is-error');
            librarySearchFeedback.textContent = 'Search could not be updated. Check your connection and try again.';
        } finally {
            if (activeSearchController === controller) {
                activeSearchController = null;
            }
        }
    };

    const submitChangedSearch = () => {
        window.clearTimeout(searchTimeout);

        if (librarySearchInput.value.trim() === (librarySearchForm.dataset.currentQuery || '').trim()) {
            activeSearchController?.abort();
            activeSearchController = null;
            searchRequestNumber += 1;
            librarySearchFeedback.textContent = '';
            librarySearchFeedback.classList.add('sr-only');
            librarySearchFeedback.classList.remove('is-error');

            return;
        }

        activeSearchController?.abort();
        activeSearchController = null;
        searchRequestNumber += 1;
        librarySearchFeedback.textContent = '';
        librarySearchFeedback.classList.add('sr-only');
        librarySearchFeedback.classList.remove('is-error');
        searchTimeout = window.setTimeout(() => {
            void updateLibrarySearch();
        }, 300);
    };

    librarySearchInput.addEventListener('input', () => {
        if (!isComposing) {
            submitChangedSearch();
        }
    });
    librarySearchForm.addEventListener('submit', (event) => {
        event.preventDefault();
        void updateLibrarySearch();
    });
    librarySearchInput.addEventListener('compositionstart', () => {
        isComposing = true;
        window.clearTimeout(searchTimeout);
    });
    librarySearchInput.addEventListener('compositionend', () => {
        isComposing = false;
        submitChangedSearch();
    });
}
const userSearchForm = document.querySelector('[data-user-live-search]');
const userSearchInput = userSearchForm?.querySelector('input[name="q"]');
let userResults = document.querySelector('[data-user-results]');
const userSearchFeedback = document.querySelector('[data-user-search-feedback]');

if (
    userSearchForm instanceof HTMLFormElement
    && userSearchInput instanceof HTMLInputElement
    && userResults instanceof HTMLElement
    && userSearchFeedback instanceof HTMLElement
) {
    let userSearchTimeout;
    let userSearchController = null;
    let userSearchRequestNumber = 0;
    let isComposingUserSearch = false;

    const updateUserSearch = async () => {
        window.clearTimeout(userSearchTimeout);
        const query = userSearchInput.value.trim();

        if (query === (userSearchForm.dataset.currentQuery || '').trim()) {
            userSearchController?.abort();
            userSearchController = null;
            userSearchRequestNumber += 1;
            userSearchFeedback.textContent = '';
            userSearchFeedback.classList.add('sr-only');
            userSearchFeedback.classList.remove('is-error');
            return;
        }

        userSearchController?.abort();
        const controller = new AbortController();
        userSearchController = controller;
        const requestNumber = ++userSearchRequestNumber;
        const requestUrl = new URL(userSearchForm.action, window.location.href);
        const parameters = new URLSearchParams();

        new FormData(userSearchForm).forEach((value, key) => {
            if (typeof value === 'string' && value !== '') {
                parameters.set(key, value);
            }
        });

        if (query === '') {
            parameters.delete('q');
        } else {
            parameters.set('q', query);
        }

        parameters.delete('page');
        requestUrl.search = parameters.toString();
        userSearchFeedback.classList.add('sr-only');
        userSearchFeedback.classList.remove('is-error');
        userSearchFeedback.textContent = 'Searching accounts...';

        try {
            const response = await fetch(requestUrl, {
                headers: {
                    Accept: 'text/html',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                signal: controller.signal,
            });

            if (!response.ok) {
                throw new Error(`Account search failed (${response.status}).`);
            }

            const responseDocument = new DOMParser().parseFromString(await response.text(), 'text/html');
            const nextResults = responseDocument.querySelector('[data-user-results]');
            const nextSearchForm = responseDocument.querySelector('[data-user-live-search]');

            if (!nextResults || !nextSearchForm || requestNumber !== userSearchRequestNumber) {
                throw new Error('The account search response was incomplete.');
            }

            userResults.replaceWith(nextResults);
            userResults = nextResults;
            userSearchForm.dataset.currentQuery = query;

            const currentClearLink = userSearchForm.querySelector('.clear-search');
            const nextClearLink = nextSearchForm.querySelector('.clear-search');

            if (currentClearLink && nextClearLink) {
                currentClearLink.replaceWith(nextClearLink);
            } else if (currentClearLink) {
                currentClearLink.remove();
            } else if (nextClearLink) {
                userSearchForm.append(nextClearLink);
            }

            window.history.replaceState(window.history.state, '', `${requestUrl.pathname}${requestUrl.search}`);
            userSearchFeedback.textContent = 'Account search results updated.';
        } catch (error) {
            if (error.name === 'AbortError' || requestNumber !== userSearchRequestNumber) {
                return;
            }

            userSearchFeedback.classList.remove('sr-only');
            userSearchFeedback.classList.add('is-error');
            userSearchFeedback.textContent = 'Search could not be updated. Check your connection and try again.';
        } finally {
            if (userSearchController === controller) {
                userSearchController = null;
            }
        }
    };

    const submitChangedUserSearch = () => {
        window.clearTimeout(userSearchTimeout);

        if (userSearchInput.value.trim() === (userSearchForm.dataset.currentQuery || '').trim()) {
            userSearchController?.abort();
            userSearchController = null;
            userSearchRequestNumber += 1;
            userSearchFeedback.textContent = '';
            userSearchFeedback.classList.add('sr-only');
            userSearchFeedback.classList.remove('is-error');
            return;
        }

        userSearchController?.abort();
        userSearchController = null;
        userSearchRequestNumber += 1;
        userSearchFeedback.textContent = '';
        userSearchFeedback.classList.add('sr-only');
        userSearchFeedback.classList.remove('is-error');
        userSearchTimeout = window.setTimeout(() => {
            void updateUserSearch();
        }, 300);
    };

    userSearchInput.addEventListener('input', () => {
        if (!isComposingUserSearch) {
            submitChangedUserSearch();
        }
    });
    userSearchForm.addEventListener('submit', (event) => {
        event.preventDefault();
        void updateUserSearch();
    });
    userSearchInput.addEventListener('compositionstart', () => {
        isComposingUserSearch = true;
        window.clearTimeout(userSearchTimeout);
    });
    userSearchInput.addEventListener('compositionend', () => {
        isComposingUserSearch = false;
        submitChangedUserSearch();
    });
}
const movieSourceForm = document.querySelector('.movie-source-form');
movieSourceForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submitButton = movieSourceForm.querySelector('button[type="submit"]');
    const submitLabel = submitButton?.querySelector('span');
    const loadingStatus = movieSourceForm.querySelector('[data-movie-search-loading]');
    const loadingTitle = loadingStatus?.querySelector('[data-movie-search-title]');
    const loadingDetail = loadingStatus?.querySelector('[data-movie-search-detail]');
    const defaultTitle = loadingTitle?.dataset.defaultText || 'Searching movie sources';
    const defaultDetail = loadingDetail?.dataset.defaultText || '';

    movieSourceForm.setAttribute('aria-busy', 'true');
    if (loadingStatus) {
        loadingStatus.hidden = false;
        loadingStatus.dataset.state = 'loading';
        loadingStatus.setAttribute('aria-live', 'polite');
    }
    if (loadingTitle) loadingTitle.textContent = defaultTitle;
    if (loadingDetail) loadingDetail.textContent = defaultDetail;
    if (submitButton && submitLabel) {
        submitButton.disabled = true;
        submitLabel.textContent = 'Searching...';
    }

    try {
        const searchUrl = new URL(movieSourceForm.action, window.location.href);
        for (const [name, value] of new FormData(movieSourceForm)) {
            if (typeof value === 'string') searchUrl.searchParams.set(name, value);
        }

        const response = await fetch(searchUrl, {
            headers: { Accept: 'text/html' },
            credentials: 'same-origin',
        });

        if (response.status === 409) {
            if (response.headers.get('content-type')?.includes('application/json')) {
                const result = await response.json();
                if (loadingStatus) loadingStatus.dataset.state = 'busy';
                if (loadingTitle) loadingTitle.textContent = result.message || 'يوجد بحث آخر قيد التنفيذ حالياً. يرجى الانتظار حتى اكتماله.';
                if (loadingDetail) loadingDetail.textContent = 'يمكنك بدء بحث جديد بعد اكتمال البحث الحالي.';
            } else {
                const html = await response.text();
                if (!renderInlineMovieSearchResults(html)) {
                    throw new Error('The movie search returned an unexpected response. Refresh the page and try again.');
                }
                if (loadingStatus) {
                    loadingStatus.dataset.state = 'complete';
                    loadingStatus.hidden = true;
                }
            }

            return;
        }

        if (!response.ok) {
            const result = response.headers.get('content-type')?.includes('application/json')
                ? await response.json()
                : null;
            throw new Error(result?.message || 'Could not complete the movie search. Please try again.');
        }

        const html = await response.text();
        renderInlineMovieSearchResults(html);
        if (loadingStatus) {
            loadingStatus.dataset.state = 'complete';
            loadingStatus.hidden = true;
        }
    } catch (error) {
        if (loadingStatus) loadingStatus.dataset.state = 'error';
        if (loadingTitle) loadingTitle.textContent = 'Search could not be completed';
        if (loadingDetail) loadingDetail.textContent = error.message || 'Please try again in a moment.';
        console.error('Movie source search failed', error);
    } finally {
        movieSourceForm.setAttribute('aria-busy', 'false');
        if (submitButton && submitLabel) {
            submitButton.disabled = false;
            submitLabel.textContent = 'Find movie';
        }
        if (loadingTitle && loadingStatus?.dataset.state === 'loading') loadingTitle.textContent = defaultTitle;
        if (loadingDetail && loadingStatus?.dataset.state === 'loading') loadingDetail.textContent = defaultDetail;
    }
});
if (
    movieSourceForm instanceof HTMLFormElement
    && movieSourceForm.dataset.autoSearch === 'true'
) {
    window.requestAnimationFrame(() => movieSourceForm.requestSubmit());
}

const seriesSourceForm = document.querySelector('[data-series-source-search]');
if (seriesSourceForm instanceof HTMLFormElement) {
    const loadingStatus = seriesSourceForm.querySelector('[data-series-source-loading]');
    const submitButton = seriesSourceForm.querySelector('[data-series-source-submit]');
    const submitLabel = seriesSourceForm.querySelector('[data-series-source-submit-label]');
    let isSeriesSearchPending = false;

    seriesSourceForm.addEventListener('submit', (event) => {
        event.preventDefault();
        if (isSeriesSearchPending) {
            return;
        }

        isSeriesSearchPending = true;
        seriesSourceForm.setAttribute('aria-busy', 'true');
        if (loadingStatus) {
            loadingStatus.hidden = false;
        }
        if (submitButton instanceof HTMLButtonElement) {
            submitButton.disabled = true;
        }
        if (submitLabel) {
            submitLabel.textContent = 'Searching...';
        }

        window.requestAnimationFrame(() => seriesSourceForm.submit());
    });

    if (seriesSourceForm.dataset.autoSearch === 'true') {
        window.requestAnimationFrame(() => seriesSourceForm.requestSubmit());
    }
}

const inlineMovieSourceForm = document.querySelector('[data-inline-movie-source-form]');
inlineMovieSourceForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submitButton = inlineMovieSourceForm.querySelector('button[type="submit"]');
    const status = document.querySelector('[data-inline-source-status]');
    const titleInput = inlineMovieSourceForm.querySelector('input[name="title"]');

    if (submitButton) {
        submitButton.disabled = true;
        submitButton.textContent = 'Searching…';
    }
    if (status) {
        status.hidden = false;
        status.textContent = 'Searching movie sources…';
    }

    try {
        const searchUrl = new URL(inlineMovieSourceForm.action, window.location.href);
        if (titleInput instanceof HTMLInputElement) {
            searchUrl.searchParams.set('title', titleInput.value);
        }

        const response = await fetch(searchUrl, {
            headers: { Accept: 'text/html' },
            credentials: 'same-origin',
        });
        const html = await response.text();
        if (!response.ok) {
            throw new Error(`Search failed (HTTP ${response.status}).`);
        }

        renderInlineMovieSearchResults(html);
        if (status) {
            status.hidden = true;
        }
    } catch (error) {
        console.error('Inline movie search failed', error);
        if (status) {
            status.hidden = false;
            status.textContent = error.message || 'Search could not be completed.';
        }
    } finally {
        if (submitButton) {
            submitButton.disabled = false;
            submitButton.textContent = 'Find movie →';
        }
    }
});

const renderInlineMovieSearchResults = (html) => {
    const resultDocument = new DOMParser().parseFromString(html, 'text/html');
    const resultsContainer = document.querySelector('[data-source-search-results]');
    if (!resultsContainer || !resultDocument.querySelector('.source-results-page')) {
        return false;
    }

    const fragments = [];
    for (const selector of ['.source-import-flash', '.source-results-error', '.source-results-notice', '.source-results-section', '.source-empty-state']) {
        resultDocument.querySelectorAll(selector).forEach((element) => fragments.push(element.outerHTML));
    }
    resultsContainer.innerHTML = fragments.join('');
    resultsContainer.querySelectorAll('[data-movie-import-form]').forEach((form) => {
        if (!form.querySelector('input[name="inline"]')) {
            const inlineInput = document.createElement('input');
            inlineInput.type = 'hidden';
            inlineInput.name = 'inline';
            inlineInput.value = '1';
            form.appendChild(inlineInput);
        }
    });

    const existingImports = document.querySelector('[data-source-imports]')?.closest('.movie-imports-panel');
    const returnedImports = resultDocument.querySelector('[data-source-imports]')?.closest('.movie-imports-panel');
    if (existingImports && returnedImports) {
        existingImports.outerHTML = returnedImports.outerHTML;
    }

    return true;
};

const homeDownloadProgress = document.querySelector('[data-home-download-progress]');
const homeDownloadList = homeDownloadProgress?.querySelector('[data-home-download-list]');
const homeDownloadEmpty = homeDownloadProgress?.querySelector('[data-home-download-empty]');
const homeDownloadError = homeDownloadProgress?.querySelector('[data-home-download-error]');
const homeDownloadProgressData = { movie: [], series: [] };
const homeDownloadCleanupPending = new Set();
const activeHomeDownloadStatuses = ['queued', 'starting', 'running', 'publishing', 'finalizing'];
let homeDownloadTimer;
let isRefreshingHomeDownloads = false;

const formatHomeTransferSize = (bytes) => {
    const megabytes = Math.max(0, Number(bytes) || 0) / 1048576;

    return megabytes >= 1024 ? `${(megabytes / 1024).toFixed(2)} GB` : `${megabytes.toFixed(1)} MB`;
};

const cleanupTerminalHomeImports = async (mediaType, imports) => {
    const removedIds = new Set();
    const errors = [];
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    const terminalImports = imports.filter((item) => item.can_auto_remove === true
        && ['failed', 'cancelled'].includes(item.status));

    await Promise.all(terminalImports.map(async (item) => {
        const pendingKey = `${mediaType}:${item.id}`;
        if (homeDownloadCleanupPending.has(pendingKey)) return;

        homeDownloadCleanupPending.add(pendingKey);
        try {
            if (!csrfToken || typeof item.remove_url !== 'string') {
                throw new Error(`Automatic cleanup is unavailable for this ${mediaType} import. Refresh the page and try again.`);
            }

            const response = await fetch(item.remove_url, {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                credentials: 'same-origin',
            });
            if (!response.headers.get('content-type')?.includes('application/json')) {
                throw new Error(`Could not remove the ${mediaType} import (HTTP ${response.status}). Refresh the page and try again.`);
            }

            const result = await response.json();
            if (!response.ok) {
                throw new Error(result.message || `Could not remove the ${mediaType} import (HTTP ${response.status}).`);
            }

            if (result.message) {
                errors.push(new Error(result.message));
            }
            if (result.removed === true) {
                removedIds.add(item.id);
            }
        } catch (error) {
            errors.push(error instanceof Error
                ? error
                : new Error(`Could not remove the ${mediaType} import. Refresh the page and try again.`));
        } finally {
            homeDownloadCleanupPending.delete(pendingKey);
        }
    }));

    return {
        imports: imports.filter((item) => !removedIds.has(item.id)),
        errors,
    };
};

const renderHomeDownloadProgress = () => {
    if (!homeDownloadList || !homeDownloadEmpty) return;

    const entries = [
        ...homeDownloadProgressData.movie.map((item) => ({ ...item, mediaType: 'Movie' })),
        ...homeDownloadProgressData.series.map((item) => ({ ...item, mediaType: 'Series' })),
    ].filter((item) => activeHomeDownloadStatuses.includes(item.status || 'queued'));
    homeDownloadList.replaceChildren();
    homeDownloadEmpty.hidden = entries.length > 0;
    homeDownloadEmpty.textContent = entries.length > 0
        ? ''
        : 'No active downloads. Failed and canceled attempts are cleared automatically.';

    for (const item of entries) {
        const status = item.status || 'queued';
        const phase = item.phase || status;
        const progress = Math.min(100, Math.max(0, Number(item.progress_percent) || 0));
        const activeStatuses = item.mediaType === 'Movie'
            ? ['queued', 'starting', 'running', 'publishing']
            : ['queued', 'starting', 'running', 'finalizing'];
        const isActive = activeStatuses.includes(status);
        const downloadedBytes = Math.max(0, Number(item.downloaded_bytes) || 0);
        const totalBytes = Math.max(0, Number(item.total_bytes) || 0);
        const isDeterminate = status === 'complete' || status === 'publishing'
            || totalBytes > 0 || progress > 0;
        const row = document.createElement('li');
        row.className = 'home-download-item';
        row.dataset.importStatus = status;

        const heading = document.createElement('div');
        heading.className = 'home-download-item-heading';
        const titleGroup = document.createElement('div');
        titleGroup.className = 'home-download-item-title';
        const title = document.createElement('strong');
        title.textContent = item.title || `${item.mediaType} download`;
        const summary = document.createElement('small');
        if (item.mediaType === 'Movie') {
            summary.textContent = item.quality ? `Movie · ${item.quality}` : 'Movie';
        } else {
            const completed = Math.max(0, Number(item.completed_episodes) || 0);
            const total = Math.max(0, Number(item.total_episodes) || 0);
            const currentEpisode = item.current_season_number && item.current_episode_number
                ? ` · S${String(item.current_season_number).padStart(2, '0')}E${String(item.current_episode_number).padStart(2, '0')}`
                : '';
            summary.textContent = `${completed} of ${total} episodes complete${currentEpisode}`;
        }
        titleGroup.append(title, summary);
        const statusLabel = document.createElement('span');
        statusLabel.className = 'home-download-item-status';
        statusLabel.textContent = phase;
        heading.append(titleGroup, statusLabel);

        const progressHeading = document.createElement('div');
        progressHeading.className = 'movie-import-progress-heading';
        const transfer = document.createElement('span');
        transfer.textContent = downloadedBytes > 0
            ? totalBytes > 0
                ? `${formatHomeTransferSize(downloadedBytes)} of ${formatHomeTransferSize(totalBytes)} transferred`
                : `${formatHomeTransferSize(downloadedBytes)} transferred`
            : status === 'queued'
                ? 'Waiting for a download slot'
                : phase;
        const percent = document.createElement('strong');
        percent.textContent = status === 'complete' ? '100%' : isDeterminate ? `${progress}%` : phase;
        progressHeading.append(transfer, percent);

        const track = document.createElement('div');
        track.className = 'home-download-item-track';
        track.classList.toggle('is-indeterminate', isActive && !isDeterminate);
        track.setAttribute('role', 'progressbar');
        track.setAttribute('aria-label', `${item.mediaType} download progress for ${item.title || 'selected title'}`);
        track.setAttribute('aria-valuemin', '0');
        track.setAttribute('aria-valuemax', '100');
        track.setAttribute('aria-valuenow', String(status === 'complete' ? 100 : isDeterminate ? progress : 0));
        const bar = document.createElement('span');
        bar.style.width = `${status === 'complete' ? 100 : isDeterminate ? progress : 0}%`;
        track.append(bar);

        const detail = document.createElement('small');
        detail.className = 'home-download-item-detail';
        detail.textContent = item.error || (status === 'complete'
            ? 'Ready in Friends Library.'
            : item.mediaType === 'Series'
                ? `${item.completed_episodes || 0} of ${item.total_episodes || 0} episodes complete.`
                : downloadedBytes > 0 && totalBytes > 0
                    ? `${formatHomeTransferSize(Math.max(0, totalBytes - downloadedBytes))} remaining.`
                    : '');
        detail.hidden = detail.textContent === '';

        row.append(heading, progressHeading, track, detail);
        homeDownloadList.append(row);
    }
};

const refreshHomeDownloadProgress = async (reveal = true) => {
    if (!homeDownloadProgress || isRefreshingHomeDownloads || document.hidden) return;

    const endpoints = [
        ['movie', homeDownloadProgress.dataset.movieStatusUrl],
        ['series', homeDownloadProgress.dataset.seriesStatusUrl],
    ].filter(([, url]) => url);

    if (endpoints.length === 0) {
        if (reveal) homeDownloadProgress.hidden = false;
        if (homeDownloadError) {
            homeDownloadError.textContent = 'Download status is unavailable for this account.';
            homeDownloadError.hidden = false;
        }

        return;
    }

    isRefreshingHomeDownloads = true;
    if (reveal) homeDownloadProgress.hidden = false;
    const results = await Promise.allSettled(endpoints.map(async ([mediaType, url]) => {
        const response = await fetch(url, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (!response.ok) {
            throw new Error(`Could not refresh ${mediaType} download status (HTTP ${response.status}).`);
        }

        const data = await response.json();

        return { mediaType, imports: Array.isArray(data.imports) ? data.imports : [] };
    }));

    const errors = [];
    for (const result of results) {
        if (result.status === 'rejected') {
            errors.push(result.reason);
            continue;
        }

        const cleanup = await cleanupTerminalHomeImports(result.value.mediaType, result.value.imports);
        homeDownloadProgressData[result.value.mediaType] = cleanup.imports;
        errors.push(...cleanup.errors);
    }

    renderHomeDownloadProgress();
    if (homeDownloadError) {
        homeDownloadError.textContent = errors.map((error) => error.message).join(' ');
        homeDownloadError.hidden = errors.length === 0;
    }
    const allImports = [...homeDownloadProgressData.movie, ...homeDownloadProgressData.series];
    const hasActiveImport = allImports.some((item) => activeHomeDownloadStatuses.includes(item.status));
    const hasPendingTerminalCleanup = allImports.some((item) => item.can_auto_remove === true
        && ['failed', 'cancelled'].includes(item.status));
    homeDownloadProgress.hidden = !hasActiveImport && !hasPendingTerminalCleanup && errors.length === 0;

    if ((hasActiveImport || hasPendingTerminalCleanup || errors.length > 0) && !homeDownloadTimer) {
        homeDownloadTimer = window.setInterval(refreshHomeDownloadProgress, 3000);
    } else if (!hasActiveImport && !hasPendingTerminalCleanup && errors.length === 0 && homeDownloadTimer) {
        window.clearInterval(homeDownloadTimer);
        homeDownloadTimer = undefined;
    }

    isRefreshingHomeDownloads = false;
};

homeDownloadProgress?.querySelector('[data-home-download-refresh]')?.addEventListener('click', refreshHomeDownloadProgress);
if (homeDownloadProgress) refreshHomeDownloadProgress(false);

const homeSourceSearchButtons = () => document.querySelectorAll('[data-home-source-search]');
const homeSourceSearchLoading = document.querySelector('[data-home-source-search-loading]');
const homeSourceSearchTitle = homeSourceSearchLoading?.querySelector('[data-home-source-search-title]');
const homeSourceSearchDetail = homeSourceSearchLoading?.querySelector('[data-home-source-search-detail]');
const homeSourceSearchFeedback = document.querySelector('[data-home-source-search-feedback]');
const homeSeriesResults = document.querySelector('[data-home-series-results]');
let isHomeSourceSearchPending = false;

document.addEventListener('click', async (event) => {
    const target = event.target;
    const button = target instanceof Element ? target.closest('[data-home-source-search]') : null;
    if (!(button instanceof HTMLButtonElement) || isHomeSourceSearchPending) return;

    const mediaType = button.dataset.homeSourceSearch;
    const query = button.dataset.searchQuery || '';
    if (!['movie', 'series'].includes(mediaType) || !query) return;

    isHomeSourceSearchPending = true;
    homeSourceSearchButtons().forEach((searchButton) => {
        searchButton.disabled = true;
    });
    if (homeSourceSearchFeedback) {
        homeSourceSearchFeedback.textContent = '';
        homeSourceSearchFeedback.hidden = true;
    }
    if (homeSourceSearchLoading) homeSourceSearchLoading.hidden = false;
    if (homeSourceSearchTitle) homeSourceSearchTitle.textContent = `Searching ${mediaType} sources`;
    if (homeSourceSearchDetail) homeSourceSearchDetail.textContent = `Finding matches for “${query}”.`;

    try {
        const searchUrl = new URL(button.dataset.searchUrl, window.location.href);
        searchUrl.searchParams.set(mediaType === 'movie' ? 'title' : 'query', query);
        searchUrl.searchParams.set('inline', '1');
        const response = await fetch(searchUrl, {
            headers: { Accept: 'text/html, application/json' },
            credentials: 'same-origin',
        });
        const contentType = response.headers.get('content-type') || '';
        if (contentType.includes('application/json')) {
            const data = await response.json();
            if (!response.ok) {
                const validationMessage = Object.values(data.errors || {}).flat()[0];
                throw new Error(data.message || validationMessage || `Search failed (HTTP ${response.status}).`);
            }
        }

        const html = contentType.includes('application/json') ? '' : await response.text();
        if (!response.ok) {
            const responseDocument = new DOMParser().parseFromString(html, 'text/html');
            const serverMessage = responseDocument.querySelector('[role="alert"]')?.textContent.trim();
            throw new Error(serverMessage || `Search failed (HTTP ${response.status}).`);
        }

        if (mediaType === 'movie') {
            if (!renderInlineMovieSearchResults(html)) {
                throw new Error('Movie results could not be displayed. Please try the search again.');
            }
            document.querySelector('[data-source-search-results]')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } else {
            const resultDocument = new DOMParser().parseFromString(html, 'text/html');
            const resultPage = resultDocument.querySelector('.source-results-page');
            const resultSections = resultDocument.querySelectorAll('.source-results-section, .library-studio-empty, .source-results-error');
            if (!resultPage || resultSections.length === 0 || !homeSeriesResults) {
                const message = resultDocument.querySelector('.library-studio-status[role="alert"]')?.textContent.trim();
                throw new Error(message || 'Series results could not be displayed. Please try the search again.');
            }

            const queryLabel = document.createElement('p');
            queryLabel.className = 'source-results-query home-source-results-query';
            queryLabel.textContent = `Series matches for “${query}”`;
            homeSeriesResults.replaceChildren(queryLabel);
            resultSections.forEach((section) => homeSeriesResults.append(document.importNode(section, true)));
            homeSeriesResults.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    } catch (error) {
        console.error('Friends Library source search failed', error);
        if (homeSourceSearchFeedback) {
            homeSourceSearchFeedback.textContent = error.message || 'Search could not be completed. Please try again.';
            homeSourceSearchFeedback.hidden = false;
        }
    } finally {
        isHomeSourceSearchPending = false;
        homeSourceSearchButtons().forEach((searchButton) => {
            searchButton.disabled = false;
        });
        if (homeSourceSearchLoading) homeSourceSearchLoading.hidden = true;
    }
});

document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-series-home-import]')) return;

    event.preventDefault();
    const button = form.querySelector('button[type="submit"]');
    if (button) {
        button.disabled = true;
        button.textContent = 'Starting download…';
    }

    try {
        const response = await fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        const result = await response.json();
        if (!response.ok) {
            if (result.import_id) await refreshHomeDownloadProgress();
            throw new Error(result.message || `Could not start the series download (HTTP ${response.status}).`);
        }
        if (!result.import_id) {
            throw new Error('The series download was not confirmed. Please try again.');
        }

        await refreshHomeDownloadProgress();
        homeDownloadProgress?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        if (button) {
            button.textContent = 'Download started';
            button.disabled = true;
        }
    } catch (error) {
        console.error('Series import start failed', error);
        if (homeSourceSearchFeedback) {
            homeSourceSearchFeedback.textContent = error.message || 'The series download could not be started.';
            homeSourceSearchFeedback.hidden = false;
        }
        if (button) {
            button.textContent = 'Download this series ↓';
            button.disabled = false;
        }
    }
});

document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-movie-import-form]')) {
        return;
    }
    if (!document.querySelector('[data-source-search-results]')) {
        return;
    }

    event.preventDefault();
    const button = form.querySelector('button[type="submit"]');
    const feedback = form.querySelector('[data-movie-import-feedback]');
    if (feedback) {
        feedback.textContent = '';
        feedback.hidden = true;
    }
    if (button) {
        button.disabled = true;
        button.textContent = 'Starting download…';
    }

    try {
        const response = await fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { Accept: homeDownloadProgress ? 'application/json' : 'text/html' },
            credentials: 'same-origin',
        });
        if (response.headers.get('content-type')?.includes('application/json')) {
            const result = await response.json();
            if (!response.ok) {
                if (result.import_id) await refreshHomeDownloadProgress();
                throw new Error(result.message || `Could not start download (HTTP ${response.status}).`);
            }
            if (!result.import_id) {
                throw new Error('The movie download was not confirmed. Please try again.');
            }

            await refreshHomeDownloadProgress();
            homeDownloadProgress?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            if (button) {
                button.textContent = 'Download started';
                button.disabled = true;
            }

            return;
        }

        const html = await response.text();
        if (response.ok) {
            const responseUrl = new URL(response.url, window.location.href);
            if (response.redirected && responseUrl.pathname === '/') {
                window.location.assign(responseUrl.href);
                return;
            }
            if (response.redirected && responseUrl.pathname === '/friends-library') {
                const currentUrl = new URL(window.location.href);
                currentUrl.hash = 'movie-imports-title';
                window.history.replaceState(null, '', currentUrl);
                window.location.reload();
                return;
            }
            if (!renderInlineMovieSearchResults(html)) {
                const responseDocument = new DOMParser().parseFromString(html, 'text/html');
                const serverMessage = responseDocument.querySelector('.source-results-error, [role="alert"]')?.textContent.trim();
                throw new Error(serverMessage || 'The download could not be confirmed. Refresh the page and check Recent downloads.');
            }
            document.querySelector('[data-source-search-results]')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        } else {
            const responseDocument = new DOMParser().parseFromString(html, 'text/html');
            const serverMessage = responseDocument.querySelector('.source-results-error, [role="alert"]')?.textContent.trim();
            throw new Error(serverMessage || `Could not start download (HTTP ${response.status}).`);
        }
    } catch (error) {
        console.error('Movie import start failed', error);
        if (feedback) {
            feedback.textContent = error.message || 'The download could not be started. Refresh the page and try again.';
            feedback.hidden = false;
        }
        if (button) {
            button.disabled = false;
            button.textContent = 'Download movie';
        }
    }
});

const sourceImports = document.querySelector('[data-source-imports]');
for (const form of document.querySelectorAll('[data-movie-import-form]')) {
    form.addEventListener('submit', () => {
        const button = form.querySelector('button[type="submit"]');
        if (button) {
            button.disabled = true;
            button.textContent = 'Starting download…';
        }
    });
}

if (sourceImports) {
    const rows = [...sourceImports.querySelectorAll('[data-source-import-id]')];
    const pollError = sourceImports.parentElement.querySelector('[data-import-poll-error]');
    const refreshButton = sourceImports.parentElement.querySelector('[data-import-refresh]');
    const capacityLabel = sourceImports.parentElement.querySelector('[data-import-capacity]');
    const emptyMessage = sourceImports.parentElement.querySelector('[data-import-empty]');
    let timer;
    for (const form of sourceImports.querySelectorAll('[data-import-cancel-form]')) {
        form.addEventListener('submit', () => {
            const button = form.querySelector('button[type="submit"]');
            if (button) {
                button.disabled = true;
                button.textContent = form.closest('[data-source-import-id]')?.dataset.importStatus === 'failed'
                    ? 'Removing...'
                    : 'Canceling...';
            }
        });
    }
    const refreshImports = async () => {
        if (document.hidden) return;
        try {
            const response = await fetch(sourceImports.dataset.statusUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) {
                if (pollError) {
                    pollError.textContent = `Could not refresh import status (HTTP ${response.status}). Reload this page and try again.`;
                    pollError.hidden = false;
                }

                return;
            }
            const data = await response.json();
            const imports = Array.isArray(data.imports) ? data.imports : [];
            const activeImports = imports.filter((item) => ['queued', 'starting', 'running', 'publishing'].includes(item.status));
            const visibleImports = imports.filter((item) => item.status !== 'complete');
            const capacity = data.download_capacity || {};
            if (capacityLabel) {
                const limit = Math.max(1, Number(capacity.limit) || 1);
                const active = Math.max(0, Number(capacity.active) || 0);
                const queued = Math.max(0, Number(capacity.queued) || 0);
                capacityLabel.textContent = `${active} of ${limit} download slots in use${queued > 0 ? ` · ${queued} waiting` : ''}`;
            }
            if (pollError) {
                pollError.textContent = '';
                pollError.hidden = true;
            }
            for (const item of visibleImports) {
                const row = rows.find((entry) => Number(entry.dataset.sourceImportId) === item.id);
                if (!row) continue;
                row.dataset.importStatus = item.status;
                const phase = item.phase || item.status;
                const downloadedBytes = Math.max(0, Number(item.downloaded_bytes) || 0);
                const totalBytes = Math.max(0, Number(item.total_bytes) || 0);
                const progress = Math.min(100, Math.max(0, Number(item.progress_percent) || 0));
                const isActive = ['queued', 'starting', 'running', 'publishing'].includes(item.status);
                const isDeterminate = item.status === 'publishing'
                    || totalBytes > 0 && (downloadedBytes > 0 || progress > 0 || item.status === 'complete');
                const isIndeterminate = ['starting', 'running'].includes(item.status) && !isDeterminate;
                const state = row.querySelector('[data-import-state]');
                const bytes = row.querySelector('[data-import-bytes]');
                const percent = row.querySelector('[data-import-percent]');
                const detail = row.querySelector('[data-import-progress-detail]');
                const track = row.querySelector('[data-import-track]');
                const formatTransferSize = (value) => {
                    const megabytes = value / 1048576;

                    return megabytes >= 1024 ? `${(megabytes / 1024).toFixed(2)} GB` : `${megabytes.toFixed(1)} MB`;
                };

                state.textContent = phase;
                percent.textContent = item.status === 'complete'
                    ? '100%'
                    : isDeterminate ? `${progress}%`
                        : item.status === 'queued' ? 'Queued'
                            : item.status === 'starting' ? 'Starting'
                                : item.status === 'publishing' ? 'Verifying'
                                    : item.status === 'failed' ? 'Failed'
                                        : item.status === 'cancelled' ? 'Canceled'
                                            : downloadedBytes > 0 ? 'Transfer in progress' : isActive ? 'Preparing' : `${progress}%`;
                bytes.textContent = downloadedBytes > 0
                    ? totalBytes > 0 ? `${formatTransferSize(downloadedBytes)} of ${formatTransferSize(totalBytes)} transferred` : `${formatTransferSize(downloadedBytes)} transferred · total size unknown`
                    : item.status === 'queued' ? 'Waiting for a download slot'
                        : item.status === 'starting' ? 'Starting secure download…'
                            : item.status === 'complete' ? 'Download verified and saved'
                                : item.status === 'failed' ? 'Download stopped'
                                    : item.status === 'cancelled' ? 'Download canceled'
                                        : phase;
                detail.textContent = totalBytes > 0 && downloadedBytes > 0
                    ? `${formatTransferSize(Math.max(0, totalBytes - downloadedBytes))} remaining`
                    : downloadedBytes > 0 ? 'Transfer is active. Percentage appears when the source confirms the full file size.'
                        : item.status === 'queued' ? 'The download will start as soon as a process slot is free.'
                            : item.status === 'starting' ? 'Preparing the import process and checking the media source.'
                                : item.status === 'publishing' ? 'Verifying the file and saving it to your library.'
                                    : item.status === 'complete' ? 'Ready to play in your movie library.'
                                        : item.status === 'failed' ? 'Download failed. Review the message below for details.'
                                            : item.status === 'cancelled' ? 'This import was canceled.'
                                                : phase;
                const bar = row.querySelector('[data-import-bar]');
                bar.style.width = `${isDeterminate ? progress : 0}%`;
                track.classList.toggle('is-indeterminate', isIndeterminate);
                track.setAttribute('aria-valuenow', String(isDeterminate ? progress : 0));
                track.setAttribute('aria-valuetext', isDeterminate
                    ? `${phase}, ${progress} percent, ${formatTransferSize(downloadedBytes)} of ${formatTransferSize(totalBytes)} transferred`
                    : downloadedBytes > 0 ? `${phase}, ${formatTransferSize(downloadedBytes)} transferred, total size unknown` : phase);
                row.querySelector('[data-import-error]').textContent = item.error || '';
                const cancelForm = row.querySelector('[data-import-cancel-form]');
                if (cancelForm) {
                    cancelForm.hidden = !['queued', 'starting', 'running', 'failed', 'cancelled'].includes(item.status);
                }
                const cancelButton = cancelForm?.querySelector('button[type="submit"]');
                if (cancelButton) cancelButton.textContent = item.status === 'failed'
                    ? 'Remove failed import'
                    : item.status === 'cancelled' ? 'Remove cancelled import'
                        : 'Cancel import';
                const retryForm = row.querySelector('[data-import-retry-form]');
                if (retryForm) retryForm.hidden = !item.can_start;
                const link = row.querySelector('[data-import-movie-link]');
                if (item.movie_url) { link.href = item.movie_url; link.hidden = false; }
            }
            const hasVisibleImports = Boolean(sourceImports.querySelector('[data-source-import-id]'));
            if (emptyMessage) {
                emptyMessage.hidden = hasVisibleImports;
            }

            if (!hasVisibleImports) {
                clearInterval(timer);
                return;
            }
            if (!activeImports.some((item) => ['queued', 'starting', 'running', 'publishing'].includes(item.status))) clearInterval(timer);
        } catch (error) {
            if (pollError) {
                pollError.textContent = 'Could not refresh import status. Check your connection and reload this page.';
                pollError.hidden = false;
            }
            console.error('Movie import status refresh failed', error);
        }
    };
    refreshButton?.addEventListener('click', () => refreshImports());
    if (rows.some((row) => ['queued', 'starting', 'running', 'publishing'].includes(row.dataset.importStatus))) {
        timer = setInterval(refreshImports, 2500);
        refreshImports();
    }
}

const seriesImports = document.querySelector('[data-series-imports]');
if (seriesImports) {
    const rows = [...seriesImports.querySelectorAll('[data-series-import-id]')];
    const pollError = seriesImports.parentElement.querySelector('[data-series-import-poll-error]');
    const refreshButton = seriesImports.parentElement.querySelector('[data-series-import-refresh]');
    let timer;
    const refreshSeriesImports = async () => {
        if (document.hidden) return;
        try {
            const response = await fetch(seriesImports.dataset.statusUrl, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!response.ok) {
                if (pollError) {
                    pollError.textContent = `Could not refresh series import status (HTTP ${response.status}). Reload this page and try again.`;
                    pollError.hidden = false;
                }

                return;
            }

            const data = await response.json();
            const imports = Array.isArray(data.imports) ? data.imports : [];
            if (pollError) {
                pollError.textContent = '';
                pollError.hidden = true;
            }

            const visibleImportIds = new Set(imports.map((item) => Number(item.id)));
            for (const row of seriesImports.querySelectorAll('[data-series-import-id]')) {
                if (!visibleImportIds.has(Number(row.dataset.seriesImportId))) row.remove();
            }
            const emptyState = seriesImports.parentElement.querySelector('[data-series-import-empty]');
            if (emptyState) emptyState.hidden = imports.length > 0;

            for (const item of imports) {
                const row = rows.find((entry) => Number(entry.dataset.seriesImportId) === item.id);
                if (!row) continue;

                row.dataset.importStatus = item.status;
                const phase = item.phase || item.status;
                const progress = Math.min(100, Math.max(0, Number(item.progress_percent) || 0));
                const active = ['queued', 'starting', 'running', 'finalizing'].includes(item.status);
                const state = row.querySelector('[data-series-import-state]');
                for (const status of ['queued', 'starting', 'running', 'finalizing', 'complete', 'partial', 'failed', 'cancelled']) {
                    state.classList.remove(`movie-import-state--${status}`);
                }
                state.classList.add(`movie-import-state--${item.status}`);
                state.textContent = phase;
                row.querySelector('[data-series-import-count]').textContent = `${item.completed_episodes} of ${item.total_episodes} episodes complete`;

                const currentEpisode = item.current_season_number && item.current_episode_number
                    ? `Season ${String(item.current_season_number).padStart(2, '0')} · Episode ${String(item.current_episode_number).padStart(2, '0')}`
                    : phase;
                row.querySelector('[data-series-import-current]').textContent = currentEpisode;
                row.querySelector('[data-series-import-percent]').textContent = `${progress}%`;
                const track = row.querySelector('[data-series-import-track]');
                track.classList.toggle('is-indeterminate', active && progress < 1);
                track.setAttribute('aria-valuenow', String(progress));
                row.querySelector('[data-series-import-bar]').style.width = `${progress}%`;
                const formatSeriesBytes = (value) => {
                    const megabytes = Number(value) / 1048576;
                    return megabytes >= 1024
                        ? `${(megabytes / 1024).toFixed(2)} GB`
                        : `${megabytes.toFixed(1)} MB`;
                };
                const transfer = row.querySelector('[data-series-import-transfer]');
                if (transfer) {
                    const downloadedBytes = Math.max(0, Number(item.downloaded_bytes) || 0);
                    const totalBytes = Math.max(0, Number(item.total_bytes) || 0);
                    transfer.textContent = downloadedBytes > 0
                        ? totalBytes > 0
                            ? `${formatSeriesBytes(downloadedBytes)} of ${formatSeriesBytes(totalBytes)} transferred`
                            : `${formatSeriesBytes(downloadedBytes)} transferred`
                        : '';
                    transfer.hidden = downloadedBytes <= 0;
                }
                row.querySelector('[data-series-import-error]').textContent = item.error || '';

                const retry = row.querySelector('[data-series-import-retry]');
                if (retry) retry.hidden = !item.can_retry;
                const retrySubtitles = row.querySelector('[data-series-import-retry-subtitles]');
                if (retrySubtitles) retrySubtitles.hidden = !item.can_retry_subtitles;
                const markSubtitlesReviewed = row.querySelector('[data-series-import-mark-subtitles]');
                if (markSubtitlesReviewed) markSubtitlesReviewed.hidden = !item.can_mark_subtitles_reviewed;
                const cancel = row.querySelector('[data-series-import-cancel]');
                if (cancel) cancel.hidden = !active;
                const remove = row.querySelector('[data-series-import-remove]');
                if (remove) remove.hidden = !['partial', 'failed', 'cancelled'].includes(item.status)
                    && !(item.status === 'complete' && item.can_retry_subtitles);

                for (const episode of item.items || []) {
                    const key = `s${String(episode.season_number).padStart(2, '0')}e${String(episode.episode_number).padStart(2, '0')}`;
                    const listItem = row.querySelector(`[data-series-import-item="${key}"]`);
                    if (!listItem) continue;

                    listItem.dataset.episodeStatus = episode.status;
                    listItem.querySelector('[data-series-import-item-title]').textContent = episode.title;
                    listItem.querySelector('[data-series-import-item-state]').textContent = episode.phase || episode.status;

                    const episodeDownload = listItem.querySelector('[data-series-import-item-download]');
                    if (episodeDownload) {
                        const downloadedBytes = Math.max(0, Number(episode.downloaded_bytes) || 0);
                        const totalBytes = Math.max(0, Number(episode.total_bytes) || 0);
                        if (episode.status === 'running' && (downloadedBytes > 0 || totalBytes > 0)) {
                            const formatBytes = (value) => {
                                const megabytes = value / 1048576;
                                return megabytes >= 1024
                                    ? `${(megabytes / 1024).toFixed(2)} GB`
                                    : `${megabytes.toFixed(1)} MB`;
                            };
                            episodeDownload.textContent = totalBytes > 0
                                ? `${formatBytes(downloadedBytes)} of ${formatBytes(totalBytes)}`
                                : `${formatBytes(downloadedBytes)} downloaded`;
                            episodeDownload.hidden = false;
                        } else {
                            episodeDownload.textContent = '';
                            episodeDownload.hidden = true;
                        }
                    }

                    const subtitleLabel = {
                        attached: 'Arabic subtitles added',
                        no_match: 'No Arabic subtitles matched this release',
                        not_configured: 'Subtitle provider not configured',
                        unavailable: 'Subtitle provider unavailable',
                        dismissed: 'Subtitle issue marked complete',
                        skipped_arabic_source: 'Original Arabic audio',
                    }[episode.subtitle_status] || '';
                    const subtitleStatus = listItem.querySelector('[data-series-import-subtitle-status]');
                    subtitleStatus.textContent = subtitleLabel;
                    subtitleStatus.hidden = subtitleLabel === '';

                    const episodeError = listItem.querySelector('[data-series-import-item-error]');
                    episodeError.textContent = episode.error || '';
                    episodeError.hidden = !episode.error;
                }
            }

            const activeImports = imports.some((item) => ['queued', 'starting', 'running', 'finalizing'].includes(item.status));
            if (!activeImports && timer) {
                clearInterval(timer);
                timer = undefined;
            } else if (activeImports && !timer) {
                timer = setInterval(refreshSeriesImports, 3000);
            }
        } catch (error) {
            if (pollError) {
                pollError.textContent = 'Could not refresh series import status. Check your connection and reload this page.';
                pollError.hidden = false;
            }
            console.error('Series import status refresh failed', error);
        }
    };

    refreshButton?.addEventListener('click', refreshSeriesImports);
    if (rows.some((row) => ['queued', 'starting', 'running', 'finalizing'].includes(row.dataset.importStatus))) {
        timer = setInterval(refreshSeriesImports, 3000);
        refreshSeriesImports();
    }
}
