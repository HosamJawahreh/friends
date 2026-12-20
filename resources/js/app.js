const playerPage = document.querySelector('.player-page');
const video = document.querySelector('#episode-player');

if (playerPage && video) {
    const frame = document.querySelector('#video-frame');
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
    const captionsToggle = document.querySelector('#captions-toggle');
    const fullscreenToggle = document.querySelector('#fullscreen-toggle');
    const skipFeedback = document.querySelector('#skip-feedback');
    const resumeAt = Number(playerPage.dataset.resume || 0);
    const nextUrl = playerPage.dataset.nextUrl;
    let lastSavedAt = -1;
    let saving = null;
    let hideControlsTimer;
    let skipFeedbackTimer;
    let captionsEnabled = false;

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
        document.querySelector('#center-play')?.setAttribute('aria-label', isPlaying ? 'Pause episode' : 'Play episode');
    };

    const showControls = (hideAfterDelay = true) => {
        if (!frame) {
            return;
        }

        window.clearTimeout(hideControlsTimer);
        frame.classList.remove('controls-hidden');

        if (hideAfterDelay && !video.paused) {
            hideControlsTimer = window.setTimeout(() => {
                if (!document.activeElement?.matches(':focus-visible') && brightnessPopover?.hidden !== false) {
                    frame.classList.add('controls-hidden');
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

    const setBrightnessPopoverOpen = (isOpen) => {
        if (!brightnessPopover || !brightnessToggle) {
            return;
        }

        brightnessPopover.hidden = !isOpen;
        brightnessToggle.setAttribute('aria-expanded', String(isOpen));
        showControls(!isOpen);
    };

    const updateCaptions = () => {
        if (!captionsToggle) {
            return;
        }

        const captionTracks = Array.from(video.textTracks).filter((track) => ['captions', 'subtitles'].includes(track.kind));
        if (captionTracks.length === 0) {
            return;
        }

        captionsToggle.disabled = false;
        for (const track of captionTracks) {
            track.mode = captionsEnabled ? 'showing' : 'hidden';
        }

        captionsToggle.setAttribute('aria-pressed', String(captionsEnabled));
        captionsToggle.setAttribute('aria-label', captionsEnabled ? 'Turn subtitles off' : 'Turn subtitles on');
    };

    const updateFullscreen = () => {
        const isFullscreen = document.fullscreenElement === frame || document.webkitFullscreenElement === frame;
        fullscreenToggle?.setAttribute('aria-label', isFullscreen ? 'Exit fullscreen' : 'Enter fullscreen');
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
            event.preventDefault();
            showControls();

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
    document.querySelector('#skip-backward')?.addEventListener('click', () => seekBy(-10));
    document.querySelector('#skip-forward')?.addEventListener('click', () => seekBy(10));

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

    captionsToggle?.addEventListener('click', () => {
        captionsEnabled = !captionsEnabled;
        updateCaptions();
        showControls();
    });
    video.textTracks?.addEventListener('addtrack', updateCaptions);

    fullscreenToggle?.addEventListener('click', toggleFullscreen);
    document.addEventListener('fullscreenchange', updateFullscreen);
    document.addEventListener('webkitfullscreenchange', updateFullscreen);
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
        }
    });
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
        } else if (key === 'c' && captionsToggle) {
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

        if (loading) {
            loading.hidden = true;
        }

        if (playerPage.dataset.autoplay === '1') {
            video.play().catch(() => {
                if (status) {
                    status.textContent = 'Press play when you’re ready.';
                }
            });
        }
    });

    video.addEventListener('canplay', () => {
        if (loading) {
            loading.hidden = true;
        }
    });

    video.addEventListener('waiting', () => {
        if (loading && video.currentTime > 0) {
            loading.textContent = 'Buffering episode…';
            loading.hidden = false;
        }
    });

    video.addEventListener('error', () => {
        if (loading) {
            loading.textContent = 'This video could not be loaded. Check the file and try again.';
            loading.hidden = false;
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
        if (loading) {
            loading.hidden = true;
        }
        updatePlaybackState();
        showControls();
    });
    video.addEventListener('durationchange', updateTimeAndSeek);
    video.addEventListener('volumechange', updateVolume);

    video.addEventListener('ended', () => {
        updatePlaybackState();
        void saveProgress(true, true);

        if (nextUrl) {
            window.location.assign(nextUrl);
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

const moviePage = document.querySelector('[data-movie-player-page]');
const movieVideo = document.querySelector('#movie-player');

if (moviePage && movieVideo) {
    const progressStatus = document.querySelector('#movie-progress-status');
    let lastSavedPosition = -1;
    let pendingSave = null;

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

    movieVideo.addEventListener('loadedmetadata', () => {
        const resumePosition = Number(moviePage.dataset.resume || 0);
        if (resumePosition > 3 && resumePosition < movieVideo.duration - 3) {
            movieVideo.currentTime = resumePosition;
        }
    });
    movieVideo.addEventListener('timeupdate', () => saveMovieProgress());
    movieVideo.addEventListener('pause', () => {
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
    const uploadType = isMovieUpload ? 'movie' : 'episode';
    const uploadLabel = isMovieUpload ? 'movies' : 'episodes';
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
    const defaultHelpText = isMovieUpload
        ? 'Movies upload one at a time to keep large files reliable. Add a poster if you have one; artwork is generated when omitted.'
        : 'Two files upload at a time. Assign a season and episode number to each file before uploading.';
    let items = [];
    let running = false;
    let cursor = 0;
    let activeUploads = 0;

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

        if (item.posterError) {
            setStatus(item, item.posterError, 'invalid');
            updateQueueControls();

            return;
        }

        const hasTitle = item.titleInput.value.trim() !== '';
        const hasDescription = item.descriptionInput.value.trim() !== '';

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

            setStatus(
                item,
                isDuplicate ? 'This season and episode are listed more than once' : 'Ready to upload',
                isDuplicate ? 'invalid' : 'ready',
            );
        });
    };

    const updateQueueControls = () => {
        const readyCount = items.filter((item) => item.state === 'ready').length;
        const incompleteMovieDetails = isMovieUpload && items.some((item) => item.state === 'needs-details');
        const incompleteEpisodeDetails = isSeriesUpload && items.some((item) => item.state === 'needs-details');
        let queueHelpText = defaultHelpText;

        summary.textContent = items.length === 0
            ? 'No files selected'
            : `${items.length} file${items.length === 1 ? '' : 's'} selected · ${readyCount} ready`;
        if (incompleteMovieDetails) {
            queueHelpText = 'Every movie needs its own title and description before it can be uploaded. A poster is optional.';
        } else if (isSeriesUpload && !seriesSelect.value) {
            queueHelpText = 'Choose the TV series before uploading its episodes.';
        } else if (incompleteEpisodeDetails) {
            queueHelpText = 'Choose a season and episode number for every episode you want to upload.';
        } else if (items.length > 0 && readyCount !== items.length) {
            queueHelpText = 'Files with filename or size issues will not be sent. Review the messages, then select corrected files.';
        }
        helpText.textContent = queueHelpText;
        startButton.disabled = running
            || readyCount === 0
            || (isMovieUpload && readyCount !== items.length)
            || (isSeriesUpload && (!seriesSelect.value || incompleteEpisodeDetails));
        clearButton.disabled = running || items.length === 0;
    };

    const validateFile = (file, seenFiles) => {
        if (!file.name.toLowerCase().endsWith('.mp4')) {
            return 'Choose a file with the .mp4 extension.';
        }

        if (file.size > maxFileSize) {
            return `This file is larger than the ${isMovieUpload ? '2 GB' : '500 MB'} limit.`;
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

            let titleInput = null;
            let descriptionInput = null;
            let posterInput = null;
            let seasonInput = null;
            let episodeInput = null;

            if (isMovieUpload) {
                const metadata = document.createElement('div');
                metadata.className = 'movie-upload-fields';

                const titleLabel = document.createElement('label');
                titleLabel.className = 'movie-upload-field';
                titleLabel.htmlFor = `movie-title-${index}`;
                titleLabel.textContent = 'Movie title';
                titleInput = document.createElement('input');
                titleInput.id = titleLabel.htmlFor;
                titleInput.type = 'text';
                titleInput.maxLength = 255;
                titleInput.required = true;
                titleInput.placeholder = 'Enter the movie name';
                titleInput.autocomplete = 'off';
                titleLabel.append(titleInput);

                const posterLabel = document.createElement('label');
                posterLabel.className = 'movie-upload-field';
                posterLabel.htmlFor = `movie-poster-${index}`;
                posterLabel.textContent = 'Poster (optional · JPG, PNG, WebP · 10 MB max)';
                posterInput = document.createElement('input');
                posterInput.id = posterLabel.htmlFor;
                posterInput.type = 'file';
                posterInput.accept = '.jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp';
                posterLabel.append(posterInput);

                const descriptionLabel = document.createElement('label');
                descriptionLabel.className = 'movie-upload-field';
                descriptionLabel.classList.add('movie-upload-field--wide');
                descriptionLabel.htmlFor = `movie-description-${index}`;
                descriptionLabel.textContent = 'Description';
                descriptionInput = document.createElement('textarea');
                descriptionInput.id = descriptionLabel.htmlFor;
                descriptionInput.maxLength = 2000;
                descriptionInput.required = true;
                descriptionInput.rows = 3;
                descriptionInput.placeholder = 'Write a short summary for your family';
                descriptionLabel.append(descriptionInput);

                metadata.append(titleLabel, posterLabel, descriptionLabel);
                row.append(metadata);
            }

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
                titleInput,
                descriptionInput,
                posterInput,
                posterError: null,
                seasonInput,
                episodeInput,
            };
            const initialState = error ? 'invalid' : (isMovieUpload || isSeriesUpload ? 'needs-details' : 'ready');
            const initialStatus = error || (isMovieUpload
                ? 'Add a title and description'
                : isSeriesUpload
                    ? 'Choose a series, season, and episode number'
                    : 'Ready to upload');
            setStatus(item, initialStatus, initialState);

            if (isMovieUpload) {
                titleInput.addEventListener('input', () => updateMovieDetails(item));
                descriptionInput.addEventListener('input', () => updateMovieDetails(item));
                posterInput.addEventListener('change', () => {
                    const poster = posterInput.files?.[0];
                    item.posterError = null;

                    if (poster && !/\.(jpe?g|png|webp)$/i.test(poster.name)) {
                        item.posterError = 'Choose a JPG, PNG, or WebP poster.';
                    } else if (poster && poster.size > 10 * 1024 * 1024) {
                        item.posterError = 'Movie posters must be 10 MB or smaller.';
                    }

                    updateMovieDetails(item);
                });
            }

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

        overall.hidden = items.length === 0;
        refreshButton.hidden = true;
        if (!running) {
            startButton.textContent = `Upload ${uploadLabel}`;
        }
        updateQueueControls();
        updateProgress();
    };

    const upload = (item) => new Promise((resolve) => {
        const request = new XMLHttpRequest();
        const body = new FormData();
        body.append(uploadType, item.file, item.file.name);
        if (isMovieUpload) {
            body.append('title', item.titleInput.value.trim());
            body.append('description', item.descriptionInput.value.trim());
            if (item.posterInput.files?.[0]) {
                body.append('poster', item.posterInput.files[0], item.posterInput.files[0].name);
            }
        }
        if (isSeriesUpload) {
            body.append('series_id', seriesSelect.value);
            body.append('season_number', item.seasonInput.value);
            body.append('episode_number', item.episodeInput.value);
        }

        request.open('POST', panel.dataset.uploadUrl);
        request.setRequestHeader('Accept', 'application/json');
        request.setRequestHeader('X-CSRF-TOKEN', document.querySelector('meta[name="csrf-token"]').content);
        request.upload.addEventListener('progress', (event) => {
            if (event.lengthComputable) {
                item.transferred = Math.min(item.file.size, event.loaded);
                setStatus(item, `Uploading · ${Math.round(event.loaded / event.total * 100)}%`, 'uploading');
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
                item.transferred = item.file.size;
                const uploadedFile = payload?.[uploadType];
                const result = isMovieUpload
                    ? (uploadedFile?.title || 'Uploaded')
                    : uploadedFile
                        ? `${uploadedFile.series} · S${String(uploadedFile.season).padStart(2, '0')}E${String(uploadedFile.number).padStart(2, '0')}`
                        : 'Uploaded';
                setStatus(item, payload?.warning ? `${result} · cover pending` : `${result} · ready`, payload?.warning ? 'warning' : 'complete');
                if (payload?.warning) {
                    item.status.title = payload.warning;
                }
            } else {
                const validationMessage = payload?.errors?.title?.[0]
                    || payload?.errors?.description?.[0]
                    || payload?.errors?.poster?.[0]
                    || payload?.errors?.series_id?.[0]
                    || payload?.errors?.season_number?.[0]
                    || payload?.errors?.episode_number?.[0]
                    || payload?.errors?.episode?.[0]
                    || payload?.errors?.movie?.[0];
                const message = payload?.message === 'The POST data is too large.'
                    ? (isMovieUpload
                        ? 'PHP rejected this request because its post_max_size is too low. Set post_max_size to 2100M and upload_max_filesize to 2G in DirectAdmin.'
                        : 'PHP rejected this request because its post_max_size is too low. Use composer serve:uploads locally, or set post_max_size to 520M and upload_max_filesize to 500M in DirectAdmin.')
                    : validationMessage || payload?.message
                        || (request.status === 413
                            ? 'The hosting server rejected this size. Check the DirectAdmin PHP upload limits.'
                            : `Upload failed (${request.status || 'network error'}). Check your connection or server limits.`);
                setStatus(item, message, 'failed');
            }

            resolve();
        });

        request.addEventListener('error', () => {
            setStatus(item, 'Upload interrupted. Check your connection and select the file again.', 'failed');
            resolve();
        });
        request.addEventListener('abort', () => {
            setStatus(item, 'Upload was interrupted. Select this file again to retry.', 'failed');
            resolve();
        });
        request.send(body);
    });

    const finishQueue = () => {
        running = false;
        const needsAttention = items.some((item) => ['failed', 'invalid', 'needs-details', 'warning'].includes(item.state));
        const uploadedCount = items.filter((item) => ['complete', 'warning'].includes(item.state)).length;
        startButton.disabled = true;
        startButton.textContent = needsAttention ? 'Review upload results' : 'Uploads complete';
        clearButton.disabled = false;
        fileInput.disabled = false;
        if (seriesSelect) {
            seriesSelect.disabled = false;
        }
        dropzone.classList.remove('is-uploading');
        helpText.textContent = needsAttention
            ? 'Some files need attention. Correct movie details or resolve the listed file and server issues, then retry or clear the queue.'
            : `All selected ${uploadLabel} are in your private library. Refresh to see the updated library.`;
        items.forEach((item) => {
            if (item.titleInput && !['complete', 'warning'].includes(item.state)) {
                item.titleInput.disabled = false;
                item.descriptionInput.disabled = false;
                item.posterInput.disabled = false;
            }
            if (item.seasonInput && !['complete', 'warning'].includes(item.state)) {
                item.seasonInput.disabled = false;
                item.episodeInput.disabled = false;
            }
        });
        refreshButton.hidden = uploadedCount === 0;
        updateProgress();
    };

    const pumpQueue = () => {
        while (running && activeUploads < maxConcurrentUploads && cursor < items.length) {
            const item = items[cursor];
            cursor += 1;
            if (item.state !== 'ready') {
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
    if (seriesSelect) {
        seriesSelect.addEventListener('change', () => {
            items.forEach(updateSeasonOptions);
            updateSeriesEpisodeDetails();
            updateQueueControls();
        });
    }

    startButton.addEventListener('click', () => {
        if (
            running
            || !items.some((item) => item.state === 'ready')
            || (isMovieUpload && items.some((item) => item.state !== 'ready'))
            || (isSeriesUpload && (!seriesSelect.value || items.some((item) => item.state === 'needs-details')))
        ) {
            return;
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
            if (item.state === 'ready') {
                item.transferred = 0;
                if (item.titleInput) {
                    item.titleInput.disabled = true;
                    item.descriptionInput.disabled = true;
                    item.posterInput.disabled = true;
                }
                if (item.seasonInput) {
                    item.seasonInput.disabled = true;
                    item.episodeInput.disabled = true;
                }
                setStatus(item, 'Waiting in queue', 'ready');
            }
        });
        pumpQueue();
    });
    clearButton.addEventListener('click', () => {
        if (!running) {
            fileInput.value = '';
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
            fileInput.files = event.dataTransfer.files;
            renderQueue(Array.from(fileInput.files));
        }
    });
});
