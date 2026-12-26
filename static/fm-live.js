(function () {
    const RECONNECT_START = 1000;
    const RECONNECT_MAX = 30000;
    // With the delays above, this keeps trying for about 18 minutes.
    const STREAM_RETRIES = 40;
    // Without a working socket the server cannot end the current track, so clear it after this long.
    // Several reconnect attempts fit in this window, so brief drops never show the fallback.
    const METADATA_STALE_AFTER = 60000;
    const PROGRESS_INTERVAL = 30000;
    const FRESH_PERIOD_MAX = 15 * 60 * 1000;
    const SCHEDULE_RETRY_SECONDS = 30;
    const SCHEDULE_RETRY_MAX_SECONDS = 300;
    // Spread boundary refreshes across ten seconds to reduce synchronized load.
    const SCHEDULE_JITTER = 10000;
    const SCHEDULE_TIMEOUT = 10000;

    const radioPage = document.querySelector('[data-radio-live]');
    const streamElement = document.getElementById('zw-fm-stream');
    const configuredHlsSource = streamElement?.querySelector('source[type="application/x-mpegURL"]');
    let hlsSource = configuredHlsSource;
    const icecastSources = streamElement
        ? Array.from(streamElement.querySelectorAll('source:not([type="application/x-mpegURL"])'), (source) => source.cloneNode())
        : [];
    const titleNode = document.querySelector('[data-now-title]');
    const artistNode = document.querySelector('[data-now-artist]');
    let fallbackTitle = titleNode ? titleNode.textContent : '';
    let fallbackArtist = artistNode ? artistNode.textContent : '';

    const stationTitle = radioPage ? radioPage.dataset.radioTitle : '';
    const stationTagline = radioPage ? radioPage.dataset.radioTagline : '';
    const sessionArtwork = JSON.parse(radioPage?.dataset.artwork || '[]');

    const currentTitleNode = document.querySelector('[data-current-title]');
    let programName = currentTitleNode ? currentTitleNode.textContent.trim() : '';
    let currentTrack = null;
    let isPlaying = false;
    let hls = null;
    let hlsMetadataActive = false;
    let hlsMediaErrorRecovered = false;
    let hlsRecovering = false;
    let playbackRequested = false;
    let playbackAttempt = 0;

    function updateMediaSession() {
        if (!('mediaSession' in navigator)) {
            return;
        }

        // Do not repeat the station name when the programme label already contains it.
        const album = programName && !programName.includes(stationTitle)
            ? `${programName} · ${stationTitle}`
            : (programName || stationTitle);

        navigator.mediaSession.metadata = new MediaMetadata(currentTrack ? {
            title: currentTrack.title,
            artist: currentTrack.artist,
            album: album,
            artwork: sessionArtwork
        } : {
            title: stationTitle,
            artist: stationTagline,
            artwork: sessionArtwork
        });
    }

    function readTrack(payload) {
        // The feed includes non-track events; tracks require both a title and an artist.
        const title = String(payload.title || '').trim();
        const artist = String(payload.artist || '').trim();
        return title && artist ? {title: title, artist: artist} : null;
    }

    function renderNow(track) {
        const changed = track?.title !== currentTrack?.title || track?.artist !== currentTrack?.artist;
        currentTrack = track;
        // Avoid redundant Media Session assignments and system UI redraws.
        if (changed) {
            updateMediaSession();
        }

        const title = track ? track.title : fallbackTitle;
        const artist = track ? track.artist : fallbackArtist;

        // The container is aria-live, so rewriting identical text would re-announce it.
        if (titleNode.textContent === title && artistNode.textContent === artist) {
            return;
        }

        titleNode.textContent = title;
        artistNode.textContent = artist;
    }

    function renderFallback() {
        renderNow(null);
    }

    let reconnectDelay = RECONNECT_START;
    let reconnectTimer = null;
    let staleTimer = null;
    let socket = null;

    function scheduleReconnect() {
        clearTimeout(reconnectTimer);
        // A hidden tab cannot show the metadata, but the lock screen still can while playing.
        if (hlsMetadataActive || (document.hidden && !isPlaying)) {
            return;
        }

        reconnectTimer = setTimeout(connectMetadata, reconnectDelay);
        reconnectDelay = Math.min(reconnectDelay * 2, RECONNECT_MAX);
    }

    function connectMetadata() {
        if (
            hlsMetadataActive
            || (document.hidden && !isPlaying)
            || !radioPage
            || !radioPage.dataset.metadataUrl
            || !('WebSocket' in window)
            || (socket && socket.readyState < WebSocket.CLOSING)
        ) {
            return;
        }

        clearTimeout(reconnectTimer);
        // A new socket can fail to open or stay silent, so the shown track expires unless it reports.
        startStaleTimer();

        try {
            socket = new WebSocket(radioPage.dataset.metadataUrl);
        } catch (error) {
            scheduleReconnect();
            return;
        }

        socket.addEventListener('open', function () {
            reconnectDelay = RECONNECT_START;
        });

        socket.addEventListener('message', function (event) {
            if (hlsMetadataActive) {
                return;
            }

            let payload;
            try {
                payload = JSON.parse(event.data);
            } catch (error) {
                return;
            }

            if (!payload || typeof payload !== 'object') {
                return;
            }

            clearStaleTimer();

            // The server owns track expiry and delays updates to match the stream; expires_at
            // excludes that delay, so a local timer on it would flap between songs.
            const track = readTrack(payload);
            if (!track) {
                // A track-less update (programme name or station text) ends the current track.
                if (!payload.type || payload.type === 'metadata_update') {
                    renderFallback();
                }
                return;
            }

            renderNow(track);
        });

        socket.addEventListener('close', handleSocketClose);
    }

    // Reconnect from `close` so failed and clean disconnects share one path.
    function handleSocketClose(event) {
        // A suspended or superseded socket can finish closing after it was let go.
        if (event.target !== socket) {
            return;
        }

        startStaleTimer();
        scheduleReconnect();
    }

    // Every connect and every close calls this, so only the first one since the last report
    // starts the countdown.
    function startStaleTimer() {
        if (staleTimer === null) {
            staleTimer = setTimeout(renderFallback, METADATA_STALE_AFTER);
        }
    }

    function clearStaleTimer() {
        clearTimeout(staleTimer);
        staleTimer = null;
    }

    // An intentional close is not an outage, so it neither reconnects nor expires the track.
    function suspendMetadata() {
        clearTimeout(reconnectTimer);
        clearStaleTimer();
        const suspended = socket;
        socket = null;
        suspended?.close();
    }

    function setHlsMetadataActive(active) {
        hlsMetadataActive = active;
        if (active) {
            suspendMetadata();
        } else {
            connectMetadata();
        }
    }

    function resumeFeeds() {
        if (!socket || socket.readyState >= WebSocket.CLOSING) {
            connectMetadata();
        }

        if (scheduleStale) {
            scheduleStale = false;
            refreshSchedule();
        }
    }

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            if (!isPlaying) {
                // Suspend the idle metadata socket while the page is hidden.
                suspendMetadata();
            }
            return;
        }

        resumeFeeds();
    });

    let progressTimer = null;
    function startProgress() {
        clearInterval(progressTimer);
        progressTimer = null;

        const wrap = document.querySelector('[data-progress]');
        if (!wrap || wrap.hidden) {
            return;
        }

        const bar = wrap.querySelector('[data-progress-bar]');
        const label = wrap.querySelector('[data-progress-label]');
        const start = Number(wrap.dataset.start) * 1000;
        const end = Number(wrap.dataset.end) * 1000;
        const span = end - start;
        if (!bar || !label || !(span > 0)) {
            return;
        }

        const formatRemaining = function (minutes) {
            if (minutes < 60) {
                return `${minutes} min te gaan`;
            }

            const hours = Math.floor(minutes / 60);
            const rest = minutes % 60;
            return rest > 0 ? `${hours} uur ${rest} min te gaan` : `${hours} uur te gaan`;
        };

        const tick = function () {
            const now = Date.now();
            const done = Math.min(Math.max(now - start, 0), span);
            bar.style.width = `${Math.round((done / span) * 100)}%`;

            const minutes = Math.ceil((end - now) / 60000);
            if (minutes > 0) {
                const freshPeriod = Math.min(FRESH_PERIOD_MAX, span * 0.15);
                label.textContent = done < freshPeriod ? 'net gestart' : formatRemaining(minutes);
                return;
            }

            // Mark the timer as ended while the boundary refresh catches up.
            label.textContent = 'afgelopen';
            clearInterval(progressTimer);
            progressTimer = null;
        };

        progressTimer = setInterval(tick, PROGRESS_INTERVAL);
        tick();
    }

    function applyHeadshot(root, photo) {
        if (!photo) {
            return;
        }
        const image = root.querySelector('[data-headshot-image]');
        image.src = photo.src;
        image.srcset = photo.srcset;
        image.hidden = false;
        root.querySelector('[data-headshot-placeholder]').hidden = true;
    }

    function renderCurrentMakers(show) {
        const wrap = document.querySelector('[data-current-makers]');
        const portraits = document.querySelector('[data-current-portraits]');
        const names = document.querySelector('[data-current-maker-names]');
        const template = document.querySelector('[data-portrait-template]');
        if (!wrap || !portraits || !names || !template) {
            return;
        }

        const label = show ? show.makers_label || '' : '';
        names.textContent = label;
        wrap.hidden = !label;

        const makers = show && Array.isArray(show.makers) ? show.makers : [];
        portraits.replaceChildren();
        makers.slice(0, 2).forEach((maker) => {
            const portrait = template.content.firstElementChild.cloneNode(true);
            applyHeadshot(portrait, maker.photo);
            portraits.append(portrait);
        });
        portraits.hidden = !portraits.childElementCount;
    }

    function renderProgress(current) {
        const wrap = document.querySelector('[data-progress]');
        if (!wrap) {
            return;
        }

        wrap.hidden = !current.show;
        if (current.show) {
            wrap.dataset.start = current.start;
            wrap.dataset.end = current.end;
            wrap.querySelector('[data-progress-start]').textContent = current.start_time;
            wrap.querySelector('[data-progress-end]').textContent = current.end_time;
        }

        startProgress();
    }

    function renderUpcoming(items) {
        const section = document.querySelector('[data-upcoming]');
        const list = document.querySelector('[data-upcoming-list]');
        const template = document.querySelector('[data-upcoming-template]');
        if (!section || !list || !template) {
            return;
        }

        list.replaceChildren();
        items.forEach((item) => {
            if (!item.show) {
                return;
            }

            const card = template.content.firstElementChild.cloneNode(true);
            const makers = Array.isArray(item.show.makers) ? item.show.makers : [];
            const label = card.querySelector('[data-upcoming-label]');
            const title = card.querySelector('[data-upcoming-title]');
            const makerNames = card.querySelector('[data-upcoming-makers]');

            card.href = item.show.link;
            card.querySelector('[data-upcoming-time]').textContent = item.start_time;
            label.textContent = item.label || '';
            label.hidden = !item.label;
            title.textContent = item.show.title;
            title.classList.toggle('mt-0.5', Boolean(item.label));
            makerNames.textContent = item.show.makers_label || '';
            makerNames.hidden = !makerNames.textContent;

            applyHeadshot(card, makers.find((maker) => maker.photo)?.photo);

            list.append(card);
        });
        section.hidden = !list.childElementCount;
    }

    let scheduleTimer = null;
    let schedulePending = false;
    let scheduleStale = false;
    let scheduleRetrySeconds = SCHEDULE_RETRY_SECONDS;

    function queueScheduleRefresh(seconds) {
        clearTimeout(scheduleTimer);
        const delay = Math.max(1, Number(seconds) || SCHEDULE_RETRY_SECONDS) * 1000;
        // Broadcast boundaries are inclusive server-side, so fetch just after the old slot ends.
        scheduleTimer = setTimeout(refreshSchedule, delay + 1000 + Math.random() * SCHEDULE_JITTER);
    }

    function applySchedule(schedule) {
        const current = schedule.current;
        if (!current) {
            queueScheduleRefresh(schedule.refresh_after);
            return;
        }

        const status = document.querySelector('[data-current-status]');
        const title = document.querySelector('[data-current-title]');
        status.textContent = current.show
            ? `Nu live · ${current.start_time} – ${current.end_time}`
            : `Nu op ${stationTitle}`;
        title.textContent = current.name;
        programName = current.name;
        updateMediaSession();

        renderCurrentMakers(current.show);
        renderProgress(current);
        renderUpcoming(Array.isArray(schedule.upcoming) ? schedule.upcoming : []);

        if (!streamElement) {
            // Preserve active track metadata while updating its fallback.
            const showingFallback = titleNode.textContent === fallbackTitle;
            fallbackTitle = current.name;
            fallbackArtist = current.show ? current.show.makers_label || '' : '';
            if (showingFallback) {
                renderFallback();
            }
        }

        queueScheduleRefresh(schedule.refresh_after);
    }

    async function refreshSchedule() {
        if (!radioPage || !radioPage.dataset.scheduleUrl || schedulePending) {
            return;
        }

        // Defer hidden-tab refreshes unless playback needs current Media Session metadata.
        if (document.hidden && !isPlaying) {
            scheduleStale = true;
            return;
        }

        schedulePending = true;
        try {
            const response = await fetch(radioPage.dataset.scheduleUrl, {
                cache: 'no-store',
                headers: {Accept: 'application/json'},
                signal: AbortSignal.timeout(SCHEDULE_TIMEOUT)
            });
            if (!response.ok) {
                throw new Error(`Schedule request failed with ${response.status}`);
            }

            const payload = await response.json();
            if (!payload || !payload.fm || !payload.fm.schedule) {
                throw new Error('Schedule response is incomplete');
            }

            scheduleRetrySeconds = SCHEDULE_RETRY_SECONDS;
            applySchedule(payload.fm.schedule);
        } catch (error) {
            // Exponential backoff plus jitter limits retries during endpoint failures.
            queueScheduleRefresh(scheduleRetrySeconds);
            scheduleRetrySeconds = Math.min(scheduleRetrySeconds * 2, SCHEDULE_RETRY_MAX_SECONDS);
        } finally {
            schedulePending = false;
        }
    }

    function setupVolume(audio, volumeGroup) {
        const volumeToggle = volumeGroup.querySelector('[data-volume-toggle]');
        const volumePanel = volumeGroup.querySelector('[data-volume-panel]');
        const volumeControl = volumeGroup.querySelector('[data-volume]');
        const volumeValue = volumeGroup.querySelector('[data-volume-value]');
        // A template edit that drops one hook must not take the player down with it.
        if (!volumeToggle || !volumePanel || !volumeControl || !volumeValue) {
            return;
        }

        const setVolumeOpen = function (open) {
            volumePanel.hidden = !open;
            volumeToggle.setAttribute('aria-expanded', String(open));
        };

        const renderVolume = function () {
            const volume = audio.muted ? 0 : audio.volume;
            const percentage = Math.round(volume * 100);
            volumeControl.value = percentage;
            volumeControl.setAttribute('aria-valuetext', `${percentage}%`);
            volumeValue.textContent = `${percentage}%`;
        };

        volumeControl.addEventListener('input', function () {
            audio.muted = false;
            audio.volume = Number(volumeControl.value) / 100;
        });
        volumeToggle.addEventListener('click', function () {
            const open = volumePanel.hidden;
            setVolumeOpen(open);
            if (open) {
                volumeControl.focus();
            }
        });
        volumeGroup.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !volumePanel.hidden) {
                setVolumeOpen(false);
                volumeToggle.focus();
            }
        });
        // Escape only reaches this group while focus is inside it, so tabbing away must dismiss too.
        // Native range controls can report no related target during pointer interaction; the
        // document click handler below still closes the panel for an actual outside click.
        volumeGroup.addEventListener('focusout', function (event) {
            if (event.relatedTarget && !volumeGroup.contains(event.relatedTarget)) {
                setVolumeOpen(false);
            }
        });
        document.addEventListener('click', function (event) {
            if (!volumePanel.hidden && !volumeGroup.contains(event.target)) {
                setVolumeOpen(false);
            }
        });
        audio.addEventListener('volumechange', renderVolume);
        renderVolume();
    }

    // hls.js and Safari's native HLS both surface timed ID3 as cues on a hidden metadata track,
    // one frame per cue with value {key, data}. The browser fires cuechange on the audio clock,
    // so the title flips when the listener hears the change.
    function watchTimedMetadata() {
        const watchTrack = function (track) {
            if (track.kind !== 'metadata') {
                return;
            }
            track.mode = 'hidden';
            track.addEventListener('cuechange', function () {
                const frames = {};
                for (const cue of track.activeCues || []) {
                    if (cue.value?.key) {
                        frames[cue.value.key] = cue.value.data;
                    }
                }

                if (!String(frames.TIT2 || '').trim()) {
                    return;
                }

                // Transfer metadata ownership to HLS only after timed ID3 provides a title.
                setHlsMetadataActive(true);

                // Liquidsoap sends title-only programme or news metadata; treat it as the end of
                // the current track.
                renderNow(readTrack({title: frames.TIT2, artist: frames.TPE1}));
            });
        };

        Array.from(streamElement.textTracks).forEach(watchTrack);
        streamElement.textTracks.addEventListener('addtrack', (event) => watchTrack(event.track));
    }

    function useIcecastFallback() {
        const resume = playbackRequested;
        const replaceHlsMetadata = hlsMetadataActive;
        hlsRecovering = false;
        hls?.destroy();
        hls = null;
        hlsSource = null;

        // hls.js can leave its revoked blob URL on the media element when a <source> child wins
        // mediaSrc detection. Remove both that URL and HLS itself before native source selection;
        // otherwise load() picks the dead blob or retries HLS instead of reaching Icecast.
        streamElement.removeAttribute('src');
        streamElement.replaceChildren(...icecastSources.map((source) => source.cloneNode()));

        // Preserve a current WebSocket title when HLS fails before its first usable ID3 cue.
        // Once HLS owned the display, clear its now-stale title while the socket reconnects.
        if (replaceHlsMetadata) {
            renderFallback();
        }
        setHlsMetadataActive(false);
        streamElement.load();

        if (resume) {
            playbackAttempt++;
            streamElement.play()?.catch(() => {});
        }
    }

    // A failed attempt on Icecast gives HLS another chance: Icecast can be the one that stays down.
    function restoreHls() {
        if (hlsSource !== configuredHlsSource) {
            hlsSource = configuredHlsSource;
            streamElement.prepend(hlsSource);
        }
    }

    function setupHls() {
        const Hls = window.Hls;
        if (!hls && hlsSource && Hls?.isSupported()) {
            hls = new Hls({autoStartLoad: false});
            hlsMediaErrorRecovered = false;
            hls.on(Hls.Events.ERROR, function (_event, data) {
                if (!data.fatal) {
                    return;
                }

                if (data.type === Hls.ErrorTypes.MEDIA_ERROR && !hlsMediaErrorRecovered) {
                    hlsMediaErrorRecovered = true;
                    hlsRecovering = playbackRequested;
                    hls.recoverMediaError();
                    // hls.js stops loading before emitting a terminal error. recoverMediaError()
                    // only restarts a previously active instance, so resume it explicitly.
                    if (playbackRequested) {
                        hls.startLoad(-1);
                        playbackAttempt++;
                        streamElement.play()?.catch(() => {});
                    }
                    return;
                }

                // Without Icecast, the retry after the buffer runs dry restarts HLS itself.
                if (icecastSources.length) {
                    useIcecastFallback();
                }
            });
            hls.attachMedia(streamElement);
        }

        // A stop also cancels the request for the playlist, and hls.js does not repeat it by itself.
        if (hls && !hls.levels.length) {
            hls.loadSource(hlsSource.src);
        }
    }

    function setupPlayer() {
        const button = document.querySelector('[data-play]');
        if (!button) {
            return;
        }

        const volumeGroup = document.querySelector('[data-volume-control]');

        if (!streamElement) {
            button.hidden = true;
            if (volumeGroup) {
                volumeGroup.hidden = true;
            }
            return;
        }

        const playIcon = button.querySelector('[data-play-icon="play"]');
        const pauseIcon = button.querySelector('[data-play-icon="pause"]');
        const setPlaying = function (playing) {
            isPlaying = playing;
            button.setAttribute('aria-label', playing ? 'Pauzeer' : 'Luister live');
            playIcon.hidden = playing;
            pauseIcon.hidden = !playing;

            if ('mediaSession' in navigator) {
                navigator.mediaSession.playbackState = playing ? 'playing' : 'paused';
            }
        };
        let retryTimer = null;
        let steadyTimer = null;
        // Stays null until there has been sound, so a first start that fails shows that at once.
        let retriesLeft = null;
        const cancelRetry = function () {
            clearTimeout(retryTimer);
            clearTimeout(steadyTimer);
            retryTimer = null;
        };
        const resetPlayback = function () {
            playbackRequested = false;
            hlsRecovering = false;
            cancelRetry();
            setPlaying(false);
            hls?.stopLoad();
            setHlsMetadataActive(false);
        };
        const stopPlayback = function () {
            // After a closed connection the element is paused already and then sends no event.
            resetPlayback();
            streamElement.pause();
        };

        const startStream = function () {
            setupHls();
            if (hls) {
                hls.once(window.Hls.Events.LEVEL_UPDATED, function () {
                    const livePosition = hls?.liveSyncPosition;
                    if (Number.isFinite(livePosition) && livePosition - streamElement.currentTime > 2) {
                        streamElement.currentTime = livePosition;
                    }
                });
                hls.startLoad(-1);
            } else {
                // Reload native sources before playing so a live stream resumes at its edge.
                streamElement.load();
            }
            const attempt = ++playbackAttempt;
            streamElement.play()?.catch(() => {
                // A newer play request owns the state. In particular, hls.js recovery can abort
                // an older play() promise after its replacement is already running.
                if (attempt === playbackAttempt) {
                    handleStreamFailure();
                }
            });
        };

        // A dropped connection fails every source at once, and a stalled one gives no error at all.
        // Keep restarting until there is sound, the listener stops or the attempts run out.
        const scheduleRetry = function (delay = RECONNECT_MAX) {
            cancelRetry();
            retryTimer = setTimeout(function () {
                // Offline, keep the retry pending without using up an attempt.
                if (!navigator.onLine) {
                    return;
                }
                if (!retriesLeft) {
                    stopPlayback();
                    return;
                }
                retriesLeft--;
                // This attempt can stall too.
                scheduleRetry();

                if (hlsSource && icecastSources.length) {
                    useIcecastFallback();
                } else {
                    restoreHls();
                    startStream();
                }
            }, delay);
        };

        // The timer runs late in a silent background tab and does nothing offline, so going online
        // and returning to the tab do not wait for it.
        const resumeStream = function (event) {
            if (retryTimer !== null && (event.type === 'online' || !document.hidden)) {
                scheduleRetry();
                startStream();
            }
        };

        const handleStreamFailure = function () {
            if (playbackRequested && retriesLeft) {
                scheduleRetry(Math.min(RECONNECT_START * 2 ** (STREAM_RETRIES - retriesLeft), RECONNECT_MAX));
            } else {
                resetPlayback();
            }
        };

        const startPlayback = function () {
            playbackRequested = true;
            if (retriesLeft !== null) {
                retriesLeft = STREAM_RETRIES;
            }
            // A play command from the system can come while a retry waits, which would cut this start short.
            if (retryTimer !== null) {
                scheduleRetry();
            }
            startStream();
            setPlaying(true);
            updateMediaSession();

            // Media Session can start playback while hidden; reconnect its feeds too.
            resumeFeeds();
        };

        streamElement.addEventListener('playing', function () {
            hlsRecovering = false;
            cancelRetry();
            retriesLeft ??= STREAM_RETRIES;
            // A server can accept the connection and close it again, so only sound that lasts
            // resets the delays.
            steadyTimer = setTimeout(function () {
                retriesLeft = STREAM_RETRIES;
            }, RECONNECT_MAX);
            setPlaying(true);
        });
        // hls.js can still recover by itself. A shorter wait would move the listener to Icecast
        // too soon.
        streamElement.addEventListener('waiting', function () {
            if (playbackRequested && retriesLeft !== null && retryTimer === null) {
                scheduleRetry();
            }
        });
        window.addEventListener('online', resumeStream);
        document.addEventListener('visibilitychange', resumeStream);
        streamElement.addEventListener('pause', function () {
            // Some engines briefly pause the media element while hls.js swaps codecs during
            // recovery. Only suppress that internal pause: a user action resets the recovery
            // before pause() and must still stop loading immediately.
            if (hlsRecovering) {
                return;
            }

            // A closed connection pauses the element too, as an error or as the end of the stream.
            if (streamElement.error || streamElement.ended) {
                handleStreamFailure();
                return;
            }

            // A browser can pause playback itself after lost audio focus, unplugged headphones,
            // or an incoming call. Treat that exactly like an explicit stop so a later HLS error
            // cannot unexpectedly resume audio through recovery or the Icecast fallback.
            resetPlayback();
        });
        // Fires for a source that dies after it was already selected, such as a mid-stream decode
        // failure. Running out of candidates does not reach this handler.
        streamElement.addEventListener('error', function () {
            if (!hls && icecastSources.length && streamElement.currentSrc === hlsSource?.src) {
                useIcecastFallback();
                return;
            }
            handleStreamFailure();
        });

        // Exhausting every <source> leaves the element in NETWORK_NO_SOURCE and fires no error on
        // the element itself, so the button would sit on "Pauzeer" forever after a failed start.
        // Each rejected candidate fires its own error, which capture picks up on the way down, and
        // the network state settles one task later.
        streamElement.addEventListener('error', function (event) {
            if (event.target === hlsSource) {
                // A browser without HLS support can reject this candidate while the WebSocket
                // already shows a valid track. Only discard metadata that actually came from HLS.
                if (hlsMetadataActive) {
                    renderFallback();
                }
                setHlsMetadataActive(false);
            }

            setTimeout(function () {
                if (streamElement.networkState === HTMLMediaElement.NETWORK_NO_SOURCE) {
                    handleStreamFailure();
                }
            });
        }, true);

        button.addEventListener('click', function () {
            // Follow what the button shows. While the page retries, the element can be paused or not.
            if (isPlaying) {
                stopPlayback();
                return;
            }

            startPlayback();
        });

        if ('mediaSession' in navigator) {
            navigator.mediaSession.setActionHandler('play', startPlayback);
            navigator.mediaSession.setActionHandler('pause', stopPlayback);
            try {
                navigator.mediaSession.setActionHandler('stop', stopPlayback);
            } catch (error) {
                // Some browsers expose Media Session without the `stop` action.
            }
        }

        if (hlsSource) {
            watchTimedMetadata();
        }

        // Last: playback is the primary control, so it gets wired before the secondary one.
        if (volumeGroup) {
            setupVolume(streamElement, volumeGroup);
        }
    }

    startProgress();
    setupPlayer();
    connectMetadata();
    if (radioPage) {
        queueScheduleRefresh(radioPage.dataset.scheduleRefreshAfter);
    }

})();
