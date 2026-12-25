import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const playerSource = readFileSync(new URL('../static/fm-live.js', import.meta.url), 'utf8');

class FakeEventTarget {
    constructor() {
        this.listeners = new Map();
    }

    addEventListener(type, listener) {
        const listeners = this.listeners.get(type) || [];
        listeners.push(listener);
        this.listeners.set(type, listeners);
    }

    removeEventListener(type, listener) {
        const listeners = this.listeners.get(type) || [];
        this.listeners.set(type, listeners.filter((candidate) => candidate !== listener));
    }

    dispatch(type, detail = {}) {
        const event = {target: this, ...detail};
        for (const listener of [...(this.listeners.get(type) || [])]) {
            listener(event);
        }
    }
}

class FakeSource extends FakeEventTarget {
    constructor(src, type) {
        super();
        this.src = src;
        this.type = type;
    }

    cloneNode() {
        return new FakeSource(this.src, this.type);
    }
}

class FakeTextTracks extends FakeEventTarget {
    constructor() {
        super();
        this.tracks = [];
    }

    [Symbol.iterator]() {
        return this.tracks[Symbol.iterator]();
    }

    add(track) {
        this.tracks.push(track);
        this.dispatch('addtrack', {track});
    }
}

class FakeAudio extends FakeEventTarget {
    constructor(sources, {deferFirstPlay = false} = {}) {
        super();
        this.sources = sources;
        this.attributes = new Map();
        this.currentSrc = '';
        this.currentTime = 0;
        this.networkState = 1;
        this.paused = true;
        this.playCalls = 0;
        this.loadCalls = 0;
        this.unreachable = false;
        this.playError = null;
        this.textTracks = new FakeTextTracks();
        this.deferFirstPlay = deferFirstPlay;
        this.rejectFirstPlay = null;
    }

    querySelector(selector) {
        if (selector === 'source[type="application/x-mpegURL"]') {
            return this.sources.find((source) => source.type === 'application/x-mpegURL') || null;
        }
        if (selector === 'source:not([type="application/x-mpegURL"])') {
            return this.sources.find((source) => source.type !== 'application/x-mpegURL') || null;
        }
        return null;
    }

    querySelectorAll(selector) {
        if (selector === 'source:not([type="application/x-mpegURL"])') {
            return this.sources.filter((source) => source.type !== 'application/x-mpegURL');
        }
        return [];
    }

    setAttribute(name, value) {
        this.attributes.set(name, String(value));
    }

    getAttribute(name) {
        return this.attributes.get(name) ?? null;
    }

    removeAttribute(name) {
        this.attributes.delete(name);
    }

    replaceChildren(...sources) {
        this.sources = sources;
    }

    canPlayType() {
        return 'maybe';
    }

    load() {
        this.loadCalls++;
        if (this.unreachable) {
            this.networkState = 3;
            this.sources.forEach((source) => this.dispatch('error', {target: source}));
        }
    }

    play() {
        this.playCalls++;
        if (this.playError) {
            return Promise.reject(this.playError);
        }
        this.paused = false;
        if (this.deferFirstPlay && this.playCalls === 1) {
            return new Promise((_resolve, reject) => {
                this.rejectFirstPlay = reject;
            });
        }
        return Promise.resolve();
    }

    pause() {
        if (this.paused) {
            return;
        }
        this.paused = true;
        this.dispatch('pause');
    }
}

function createHarness({deferFirstPlay = false, pauseDuringRecovery = false, withHls = true, withHlsSource = true, withIcecast = true} = {}) {
    const sources = [];
    if (withHlsSource) {
        sources.push(new FakeSource('https://radio.example/live.m3u8', 'application/x-mpegURL'));
    }
    if (withIcecast) {
        sources.push(
            new FakeSource('https://radio.example/live.aac', 'audio/aac'),
            new FakeSource('https://radio.example/live.mp3', 'audio/mpeg')
        );
    }

    const audio = new FakeAudio(sources, {deferFirstPlay});
    const title = {textContent: 'ZuidWest FM'};
    const artist = {textContent: 'In heel West-Brabant'};
    const playIcon = {hidden: false};
    const pauseIcon = {hidden: true};
    const button = new FakeEventTarget();
    button.attributes = new Map();
    button.querySelector = (selector) => selector.includes('="play"') ? playIcon : pauseIcon;
    button.setAttribute = (name, value) => button.attributes.set(name, String(value));
    button.click = () => button.dispatch('click');

    const radioPage = {
        dataset: {
            artwork: '[]',
            metadataUrl: 'wss://metadata.example',
            radioTagline: 'In heel West-Brabant',
            radioTitle: 'ZuidWest FM',
            scheduleRefreshAfter: '60',
            scheduleUrl: 'https://radio.example/schedule'
        }
    };

    const selectorMap = new Map([
        ['[data-radio-live]', radioPage],
        ['[data-now-title]', title],
        ['[data-now-artist]', artist],
        ['[data-current-title]', {textContent: 'Testprogramma'}],
        ['[data-play]', button]
    ]);
    const document = new FakeEventTarget();
    document.hidden = false;
    document.querySelector = (selector) => selectorMap.get(selector) || null;
    document.getElementById = (id) => id === 'zw-fm-stream' ? audio : null;

    class FakeWebSocket extends FakeEventTarget {
        static CLOSING = 2;
        static instances = [];

        constructor(url) {
            super();
            this.url = url;
            this.readyState = 1;
            this.closed = false;
            FakeWebSocket.instances.push(this);
        }

        close() {
            this.closed = true;
            this.readyState = 3;
            this.dispatch('close');
        }

        message(payload) {
            this.dispatch('message', {data: JSON.stringify(payload)});
        }
    }

    class FakeHls {
        static Events = {ERROR: 'error', LEVEL_UPDATED: 'level-updated'};
        static ErrorTypes = {MEDIA_ERROR: 'mediaError'};
        static instances = [];
        static isSupported() {
            return true;
        }

        constructor() {
            this.listeners = new Map();
            this.onceListeners = new Map();
            this.startLoadCalls = 0;
            this.stopLoadCalls = 0;
            this.recoverMediaErrorCalls = 0;
            this.destroyCalls = 0;
            this.liveSyncPosition = 0;
            FakeHls.instances.push(this);
        }

        on(type, listener) {
            this.listeners.set(type, listener);
        }

        once(type, listener) {
            this.onceListeners.set(type, listener);
        }

        emit(type, data) {
            this.listeners.get(type)?.(type, data);
            const onceListener = this.onceListeners.get(type);
            if (onceListener) {
                this.onceListeners.delete(type);
                onceListener(type, data);
            }
        }

        loadSource(url) {
            this.url = url;
        }

        attachMedia(media) {
            this.media = media;
            media.setAttribute('src', 'blob:https://radio.example/revoked');
        }

        startLoad() {
            this.startLoadCalls++;
        }

        stopLoad() {
            this.stopLoadCalls++;
        }

        recoverMediaError() {
            this.recoverMediaErrorCalls++;
            if (pauseDuringRecovery) {
                this.media.paused = true;
                this.media.dispatch('pause');
            }
        }

        destroy() {
            this.destroyCalls++;
        }
    }

    const window = new FakeEventTarget();
    window.WebSocket = FakeWebSocket;
    if (withHls) {
        window.Hls = FakeHls;
    }

    // Step to each due timer so reconnect backoff chains fire within one advance();
    // node:test's mock.timers.tick() jumps to the end and runs a chain only once.
    const timers = new Map();
    let clock = 0;
    let nextTimer = 1;
    const advance = (ms) => {
        const until = clock + ms;
        for (;;) {
            const [id, timer] = [...timers].sort((a, b) => a[1].at - b[1].at)[0] || [];
            if (!timer || timer.at > until) {
                break;
            }
            timers.delete(id);
            clock = timer.at;
            timer.callback();
        }
        clock = until;
    };

    const mediaSession = {
        actions: new Map(),
        setActionHandler(action, handler) {
            this.actions.set(action, handler);
        }
    };

    const navigator = {mediaSession, onLine: true};

    vm.runInNewContext(playerSource, {
        AbortSignal: {timeout: () => null},
        HTMLMediaElement: {NETWORK_NO_SOURCE: 3},
        JSON,
        Math,
        MediaMetadata: class {
            constructor(metadata) {
                Object.assign(this, metadata);
            }
        },
        Number,
        Promise,
        String,
        WebSocket: FakeWebSocket,
        clearInterval() {},
        clearTimeout: (id) => timers.delete(id),
        document,
        fetch: async () => ({ok: false}),
        navigator,
        setInterval: () => 1,
        setTimeout(callback, ms = 0) {
            timers.set(nextTimer, {at: clock + ms, callback});
            return nextTimer++;
        },
        window
    });

    return {advance, audio, artist, button, document, FakeHls, FakeWebSocket, mediaSession, navigator, title, window};
}

function addMetadataTrack(harness) {
    const track = new FakeEventTarget();
    track.kind = 'metadata';
    harness.audio.textTracks.add(track);
    return (frames) => {
        track.activeCues = Object.entries(frames).map(([key, data]) => ({value: {key, data}}));
        track.dispatch('cuechange');
    };
}

test('fatal HLS errors select Icecast and preserve WebSocket metadata', () => {
    const harness = createHarness();
    harness.FakeWebSocket.instances[0].message({
        artist: 'WebSocket-artiest',
        title: 'WebSocket-titel'
    });
    harness.button.click();
    const hls = harness.FakeHls.instances[0];

    hls.emit(harness.FakeHls.Events.ERROR, {fatal: true, type: 'networkError'});

    assert.equal(hls.destroyCalls, 1);
    assert.equal(harness.audio.getAttribute('src'), null);
    assert.deepEqual(harness.audio.sources.map((source) => source.type), ['audio/aac', 'audio/mpeg']);
    assert.equal(harness.audio.loadCalls, 1);
    assert.equal(harness.audio.playCalls, 2);
    assert.equal(harness.title.textContent, 'WebSocket-titel');
    assert.equal(harness.artist.textContent, 'WebSocket-artiest');
});

test('fatal HLS errors replace owned ID3 metadata and reconnect the WebSocket', () => {
    const harness = createHarness();
    harness.button.click();
    const hls = harness.FakeHls.instances[0];
    const cue = addMetadataTrack(harness);
    cue({TIT2: 'HLS-titel', TPE1: 'HLS-artiest'});

    assert.equal(harness.FakeWebSocket.instances[0].closed, true);

    hls.emit(harness.FakeHls.Events.ERROR, {fatal: true, type: 'networkError'});

    assert.equal(harness.title.textContent, 'ZuidWest FM');
    assert.equal(harness.artist.textContent, 'In heel West-Brabant');
    assert.equal(harness.FakeWebSocket.instances.length, 2);

    harness.FakeWebSocket.instances[1].message({artist: 'Nieuwe artiest', title: 'Nieuwe titel'});

    assert.equal(harness.title.textContent, 'Nieuwe titel');
    assert.equal(harness.artist.textContent, 'Nieuwe artiest');
});

test('native HLS takes over valid ID3 metadata and falls back on playback errors', () => {
    const harness = createHarness({withHls: false});
    harness.button.click();
    harness.audio.currentSrc = 'https://radio.example/live.m3u8';
    harness.audio.dispatch('playing');
    const socket = harness.FakeWebSocket.instances[0];
    socket.message({artist: 'WebSocket-artiest', title: 'WebSocket-titel'});

    assert.equal(socket.closed, false);

    const cue = addMetadataTrack(harness);
    cue({TPE1: 'ID3 zonder titel'});

    assert.equal(socket.closed, false);
    assert.equal(harness.title.textContent, 'WebSocket-titel');
    assert.equal(harness.artist.textContent, 'WebSocket-artiest');

    cue({TIT2: 'Testtitel', TPE1: 'Testartiest'});

    assert.equal(socket.closed, true);
    assert.equal(harness.title.textContent, 'Testtitel');
    assert.equal(harness.artist.textContent, 'Testartiest');

    harness.audio.dispatch('error');

    assert.deepEqual(harness.audio.sources.map((source) => source.type), ['audio/aac', 'audio/mpeg']);
    assert.equal(harness.audio.playCalls, 2);
    assert.equal(harness.audio.paused, false);
    assert.equal(harness.button.attributes.get('aria-label'), 'Pauzeer');
});

test('an ID3 title without artist ends the current track', () => {
    const harness = createHarness();
    harness.button.click();
    const cue = addMetadataTrack(harness);
    cue({TIT2: 'HLS-titel', TPE1: 'HLS-artiest'});

    assert.equal(harness.title.textContent, 'HLS-titel');

    cue({TIT2: 'Nu: Testprogramma'});

    assert.equal(harness.title.textContent, 'ZuidWest FM');
    assert.equal(harness.artist.textContent, 'In heel West-Brabant');
    assert.equal(harness.mediaSession.metadata.title, 'ZuidWest FM');
    assert.equal(harness.mediaSession.metadata.artist, 'In heel West-Brabant');
    assert.equal(harness.FakeWebSocket.instances.length, 1);
});

test('a title-only ID3 cue takes over from WebSocket metadata', () => {
    const harness = createHarness();
    harness.button.click();
    const socket = harness.FakeWebSocket.instances[0];
    socket.message({artist: 'WebSocket-artiest', title: 'WebSocket-titel'});
    const cue = addMetadataTrack(harness);
    cue({TIT2: 'Nu: Testprogramma'});

    assert.equal(socket.closed, true);
    assert.equal(harness.title.textContent, 'ZuidWest FM');
    assert.equal(harness.artist.textContent, 'In heel West-Brabant');
});

test('fatal media recovery ignores an internal pause and still honours a user pause', () => {
    const harness = createHarness({pauseDuringRecovery: true});
    harness.button.click();
    const hls = harness.FakeHls.instances[0];

    hls.emit(harness.FakeHls.Events.ERROR, {
        fatal: true,
        type: harness.FakeHls.ErrorTypes.MEDIA_ERROR
    });

    assert.equal(hls.recoverMediaErrorCalls, 1);
    assert.equal(hls.startLoadCalls, 2);
    assert.equal(hls.stopLoadCalls, 0);
    assert.equal(harness.button.attributes.get('aria-label'), 'Pauzeer');

    harness.button.click();

    assert.equal(harness.audio.paused, true);
    assert.equal(hls.stopLoadCalls, 1);
    assert.equal(harness.button.attributes.get('aria-label'), 'Luister live');
});

test('an aborted older play promise cannot cancel recovered playback', async () => {
    const harness = createHarness({deferFirstPlay: true});
    harness.button.click();
    const hls = harness.FakeHls.instances[0];

    hls.emit(harness.FakeHls.Events.ERROR, {
        fatal: true,
        type: harness.FakeHls.ErrorTypes.MEDIA_ERROR
    });
    harness.audio.rejectFirstPlay(new Error('AbortError'));
    await Promise.resolve();

    assert.equal(harness.audio.paused, false);
    assert.equal(harness.button.attributes.get('aria-label'), 'Pauzeer');
});

test('a fatal media error after a user pause does not restart playback', () => {
    const harness = createHarness();
    harness.button.click();
    const hls = harness.FakeHls.instances[0];
    harness.button.click();
    const playCalls = harness.audio.playCalls;
    const startLoadCalls = hls.startLoadCalls;

    hls.emit(harness.FakeHls.Events.ERROR, {
        fatal: true,
        type: harness.FakeHls.ErrorTypes.MEDIA_ERROR
    });

    assert.equal(hls.recoverMediaErrorCalls, 1);
    assert.equal(hls.startLoadCalls, startLoadCalls);
    assert.equal(harness.audio.playCalls, playCalls);
    assert.equal(harness.button.attributes.get('aria-label'), 'Luister live');
});

test('a fatal network error after a user pause falls back without restarting playback', () => {
    const harness = createHarness();
    harness.button.click();
    const hls = harness.FakeHls.instances[0];
    harness.button.click();
    const playCalls = harness.audio.playCalls;

    hls.emit(harness.FakeHls.Events.ERROR, {fatal: true, type: 'networkError'});

    assert.equal(hls.destroyCalls, 1);
    assert.equal(harness.audio.playCalls, playCalls);
    assert.equal(harness.audio.paused, true);
    assert.equal(harness.button.attributes.get('aria-label'), 'Luister live');
});

test('a system pause cancels recovery intent and Media Session stop stays stopped', () => {
    const harness = createHarness();
    harness.button.click();
    const hls = harness.FakeHls.instances[0];

    harness.audio.pause();
    hls.emit(harness.FakeHls.Events.ERROR, {fatal: true, type: 'networkError'});

    assert.equal(harness.audio.playCalls, 1);
    assert.equal(harness.button.attributes.get('aria-label'), 'Luister live');

    harness.button.click();
    harness.mediaSession.actions.get('stop')();
    hls.emit(harness.FakeHls.Events.ERROR, {fatal: true, type: 'networkError'});

    assert.equal(harness.audio.playCalls, 2);
    assert.equal(harness.audio.paused, true);
    assert.equal(harness.button.attributes.get('aria-label'), 'Luister live');
});

test('a system pause after restarting a recovered stream cancels fallback intent', () => {
    const harness = createHarness({pauseDuringRecovery: true});
    harness.button.click();
    const hls = harness.FakeHls.instances[0];

    hls.emit(harness.FakeHls.Events.ERROR, {
        fatal: true,
        type: harness.FakeHls.ErrorTypes.MEDIA_ERROR
    });
    harness.button.click();
    harness.button.click();
    harness.audio.pause();
    const playCalls = harness.audio.playCalls;

    hls.emit(harness.FakeHls.Events.ERROR, {fatal: true, type: 'networkError'});

    assert.equal(harness.audio.playCalls, playCalls);
    assert.equal(harness.audio.paused, true);
    assert.equal(harness.button.attributes.get('aria-label'), 'Luister live');
});

test('a late HLS error after a media element error cannot restart playback', () => {
    const harness = createHarness();
    harness.button.click();
    const hls = harness.FakeHls.instances[0];
    harness.audio.paused = true;
    harness.audio.dispatch('error');
    const playCalls = harness.audio.playCalls;

    hls.emit(harness.FakeHls.Events.ERROR, {fatal: true, type: 'networkError'});

    assert.equal(harness.audio.playCalls, playCalls);
    assert.equal(harness.audio.paused, true);
    assert.equal(harness.button.attributes.get('aria-label'), 'Luister live');
});

test('a second fatal media error falls back to Icecast', () => {
    const harness = createHarness();
    harness.button.click();
    const hls = harness.FakeHls.instances[0];
    const fatalMediaError = {fatal: true, type: harness.FakeHls.ErrorTypes.MEDIA_ERROR};

    hls.emit(harness.FakeHls.Events.ERROR, fatalMediaError);
    hls.emit(harness.FakeHls.Events.ERROR, fatalMediaError);

    assert.equal(hls.recoverMediaErrorCalls, 1);
    assert.equal(hls.destroyCalls, 1);
    assert.deepEqual(harness.audio.sources.map((source) => source.type), ['audio/aac', 'audio/mpeg']);
});

test('pausing after HLS metadata reconnects WebSocket metadata', () => {
    const harness = createHarness();
    harness.button.click();
    const cue = addMetadataTrack(harness);
    cue({TIT2: 'HLS-titel', TPE1: 'HLS-artiest'});

    harness.button.click();

    assert.equal(harness.FakeWebSocket.instances.length, 2);
    harness.FakeWebSocket.instances[1].message({artist: 'WebSocket-artiest', title: 'WebSocket-titel'});

    assert.equal(harness.title.textContent, 'WebSocket-titel');
    assert.equal(harness.artist.textContent, 'WebSocket-artiest');
    assert.equal(harness.button.attributes.get('aria-label'), 'Luister live');
});

test('rejecting the HLS source preserves WebSocket metadata', () => {
    const harness = createHarness({withHls: false});
    const hlsSource = harness.audio.sources[0];
    const socket = harness.FakeWebSocket.instances[0];
    socket.message({artist: 'WebSocket-artiest', title: 'WebSocket-titel'});

    harness.audio.dispatch('error', {target: hlsSource});

    assert.equal(socket.closed, false);
    assert.equal(harness.title.textContent, 'WebSocket-titel');
    assert.equal(harness.artist.textContent, 'WebSocket-artiest');
});

test('pausing an Icecast stream preserves the current metadata', () => {
    const harness = createHarness({withHls: false, withHlsSource: false});
    harness.button.click();
    harness.FakeWebSocket.instances[0].message({
        artist: 'Testartiest',
        title: 'Testtitel'
    });

    harness.audio.pause();

    assert.equal(harness.title.textContent, 'Testtitel');
    assert.equal(harness.artist.textContent, 'Testartiest');
    assert.equal(harness.button.attributes.get('aria-label'), 'Luister live');

    harness.button.click();

    assert.equal(harness.audio.playCalls, 2);
    assert.equal(harness.title.textContent, 'Testtitel');
    assert.equal(harness.artist.textContent, 'Testartiest');
    assert.equal(harness.button.attributes.get('aria-label'), 'Pauzeer');
});

test('a connected WebSocket keeps its track after expires_at passes', () => {
    const harness = createHarness();
    harness.FakeWebSocket.instances[0].message({
        artist: 'Testartiest',
        expires_at: '2000-01-01T00:00:00Z',
        title: 'Testtitel',
        type: 'metadata_update'
    });

    assert.equal(harness.title.textContent, 'Testtitel');

    harness.advance(10 * 60 * 1000);

    assert.equal(harness.title.textContent, 'Testtitel');
    assert.equal(harness.artist.textContent, 'Testartiest');
    assert.equal(harness.mediaSession.metadata.title, 'Testtitel');
    assert.equal(harness.mediaSession.metadata.artist, 'Testartiest');
});

test('a WebSocket outage clears the track once it outlasts the grace period', () => {
    const harness = createHarness();
    harness.FakeWebSocket.instances[0].message({artist: 'Testartiest', title: 'Testtitel'});
    const failOpenSockets = () => harness.FakeWebSocket.instances
        .filter((socket) => !socket.closed)
        .forEach((socket) => socket.close());

    for (let elapsed = 0; elapsed < 55000; elapsed += 1000) {
        failOpenSockets();
        harness.advance(1000);
    }

    assert.ok(harness.FakeWebSocket.instances.length > 2);
    assert.equal(harness.title.textContent, 'Testtitel');

    failOpenSockets();
    harness.advance(10000);

    assert.equal(harness.title.textContent, 'ZuidWest FM');
    assert.equal(harness.artist.textContent, 'In heel West-Brabant');
    assert.equal(harness.mediaSession.metadata.title, 'ZuidWest FM');
});

test('reconnecting within the grace period keeps the current track', () => {
    const harness = createHarness();
    harness.FakeWebSocket.instances[0].message({artist: 'Testartiest', title: 'Testtitel'});

    harness.FakeWebSocket.instances[0].close();
    harness.advance(1000);
    harness.FakeWebSocket.instances[1].message({artist: 'Testartiest', title: 'Testtitel'});
    harness.advance(10 * 60 * 1000);

    assert.equal(harness.FakeWebSocket.instances.length, 2);
    assert.equal(harness.title.textContent, 'Testtitel');
    assert.equal(harness.artist.textContent, 'Testartiest');
    assert.equal(harness.mediaSession.metadata.title, 'Testtitel');
});

test('background playback keeps the lock screen on the WebSocket and clears it after an outage', () => {
    const harness = createHarness({withHls: false, withHlsSource: false});
    harness.button.click();
    harness.audio.dispatch('playing');
    harness.FakeWebSocket.instances[0].message({artist: 'Testartiest', title: 'Testtitel'});
    harness.document.hidden = true;
    harness.document.dispatch('visibilitychange');

    assert.equal(harness.FakeWebSocket.instances[0].closed, false);

    harness.FakeWebSocket.instances[0].close();
    harness.advance(1000);
    harness.FakeWebSocket.instances[1].message({artist: 'Volgende artiest', title: 'Volgende titel'});

    assert.equal(harness.mediaSession.metadata.title, 'Volgende titel');
    assert.equal(harness.mediaSession.metadata.album, 'Testprogramma · ZuidWest FM');
    assert.equal(harness.mediaSession.playbackState, 'playing');

    harness.FakeWebSocket.instances[1].close();
    harness.advance(60000);

    assert.ok(harness.FakeWebSocket.instances.length > 2);
    assert.equal(harness.mediaSession.metadata.title, 'ZuidWest FM');
    assert.equal(harness.mediaSession.metadata.artist, 'In heel West-Brabant');
});

test('a superseded socket closing late does not start an outage', () => {
    const harness = createHarness();
    const oldSocket = harness.FakeWebSocket.instances[0];
    oldSocket.readyState = 2;
    harness.document.dispatch('visibilitychange');
    harness.FakeWebSocket.instances[1].message({artist: 'Testartiest', title: 'Testtitel'});

    oldSocket.readyState = 3;
    oldSocket.dispatch('close');
    harness.advance(10 * 60 * 1000);

    assert.equal(harness.FakeWebSocket.instances.length, 2);
    assert.equal(harness.title.textContent, 'Testtitel');
    assert.equal(harness.mediaSession.metadata.title, 'Testtitel');
});

test('suspending the socket in a hidden idle tab keeps the track until it reconnects', () => {
    const harness = createHarness();
    harness.FakeWebSocket.instances[0].message({artist: 'Testartiest', title: 'Testtitel'});
    harness.document.hidden = true;
    harness.document.dispatch('visibilitychange');
    harness.advance(10 * 60 * 1000);

    assert.equal(harness.FakeWebSocket.instances[0].closed, true);
    assert.equal(harness.FakeWebSocket.instances.length, 1);
    assert.equal(harness.title.textContent, 'Testtitel');

    harness.document.hidden = false;
    harness.document.dispatch('visibilitychange');

    assert.equal(harness.FakeWebSocket.instances.length, 2);
    assert.equal(harness.title.textContent, 'Testtitel');

    harness.FakeWebSocket.instances[1].message({artist: 'Volgende artiest', title: 'Volgende titel'});

    assert.equal(harness.title.textContent, 'Volgende titel');
    assert.equal(harness.mediaSession.metadata.title, 'Volgende titel');
});

test('a reconnected socket that stays silent clears the track after the grace period', () => {
    const harness = createHarness();
    harness.FakeWebSocket.instances[0].message({artist: 'Testartiest', title: 'Testtitel'});
    harness.document.hidden = true;
    harness.document.dispatch('visibilitychange');
    harness.document.hidden = false;
    harness.document.dispatch('visibilitychange');
    harness.advance(55000);

    assert.equal(harness.FakeWebSocket.instances[1].closed, false);
    assert.equal(harness.title.textContent, 'Testtitel');

    harness.advance(10000);

    assert.equal(harness.title.textContent, 'ZuidWest FM');
    assert.equal(harness.mediaSession.metadata.title, 'ZuidWest FM');
});

const label = (harness) => harness.button.attributes.get('aria-label');

function startPlaying(options) {
    const harness = createHarness(options);
    harness.button.click();
    harness.audio.dispatch('playing');
    return harness;
}

// A dropped connection takes HLS and Icecast down together.
function dropConnection(harness) {
    harness.audio.unreachable = true;
    harness.FakeHls.instances[0].emit(harness.FakeHls.Events.ERROR, {fatal: true, type: 'networkError'});
    harness.advance(0);
}

// Chrome reports a connection that closes as an error, Safari as the end; both pause the element.
function closeConnection(harness, as) {
    harness.audio[as] = as === 'error' ? {code: 2} : true;
    if (as === 'error') {
        harness.audio.dispatch('error');
    }
    harness.audio.pause();
}

// Returns the seconds, counted from now, at which the player loads a stream again.
function timeLoads(harness, seconds, limit = Infinity) {
    const times = [];
    for (let second = 1; second <= seconds && times.length < limit; second++) {
        const loads = harness.audio.loadCalls;
        harness.advance(1000);
        if (harness.audio.loadCalls > loads) {
            times.push(second);
        }
    }
    return times;
}

test('a dropped connection is retried with growing delays until there is sound', () => {
    const harness = startPlaying();
    dropConnection(harness);

    assert.deepEqual(timeLoads(harness, 100), [1, 3, 7, 15, 31, 61, 91]);

    harness.audio.unreachable = false;
    harness.audio.networkState = 2;
    harness.advance(30000);
    harness.audio.dispatch('playing');

    assert.equal(label(harness), 'Pauzeer');
    assert.deepEqual(timeLoads(harness, 600), []);
});

test('the button stops claiming to play in a long silence and a click then retries at once', () => {
    const harness = startPlaying();
    dropConnection(harness);
    harness.advance(30000);

    assert.equal(label(harness), 'Pauzeer');

    harness.advance(1000);

    assert.equal(label(harness), 'Luister live');
    assert.equal(harness.mediaSession.playbackState, 'paused');

    const loads = harness.audio.loadCalls;
    harness.button.click();

    assert.equal(harness.audio.loadCalls, loads + 1);
    assert.equal(label(harness), 'Pauzeer');
    assert.deepEqual(timeLoads(harness, 10), [1, 3, 7]);
});

test('stopping while a retry is pending is final', () => {
    const drops = [dropConnection, (harness) => closeConnection(harness, 'error')];
    const stops = [
        (harness) => harness.button.click(),
        (harness) => harness.mediaSession.actions.get('pause')(),
        (harness) => harness.mediaSession.actions.get('stop')()
    ];

    for (const drop of drops) {
        for (const stop of stops) {
            const harness = startPlaying();
            drop(harness);
            stop(harness);
            const plays = harness.audio.playCalls;
            harness.audio.unreachable = false;
            harness.window.dispatch('online');
            harness.document.dispatch('visibilitychange');
            harness.advance(60 * 60 * 1000);

            assert.equal(harness.audio.playCalls, plays);
            assert.equal(harness.audio.paused, true);
            assert.equal(label(harness), 'Luister live');
        }
    }
});

test('a pause by the system while a retry is pending is final', () => {
    const harness = startPlaying();
    dropConnection(harness);
    harness.audio.pause();

    assert.equal(label(harness), 'Luister live');
    assert.deepEqual(timeLoads(harness, 600), []);
});

test('a stream that never played is not retried and the next click starts it', () => {
    const harness = createHarness();
    harness.button.click();
    dropConnection(harness);

    assert.equal(label(harness), 'Luister live');
    assert.deepEqual(timeLoads(harness, 600), []);

    const plays = harness.audio.playCalls;
    harness.button.click();

    assert.equal(harness.audio.playCalls, plays + 1);
});

test('a stream that is down for good is left alone in the end', () => {
    const harness = startPlaying();
    dropConnection(harness);

    assert.equal(timeLoads(harness, 10 * 60).length, 23);
    assert.equal(timeLoads(harness, 10 * 60, 17).length, 17);

    const loads = harness.audio.loadCalls;
    harness.document.dispatch('visibilitychange');

    assert.equal(harness.audio.loadCalls, loads);
    assert.equal(label(harness), 'Luister live');
    assert.deepEqual(timeLoads(harness, 60 * 60), []);
});

test('a connection that closes is retried after a second, also when it had recovered before', () => {
    for (const as of ['error', 'ended']) {
        const harness = startPlaying({withHls: false, withHlsSource: false});
        for (let drop = 0; drop < 3; drop++) {
            closeConnection(harness, as);

            assert.equal(label(harness), 'Pauzeer');
            assert.deepEqual(timeLoads(harness, 60, 1), [1]);

            harness.audio[as] = null;
            harness.audio.dispatch('playing');
        }

        assert.deepEqual(timeLoads(harness, 600), []);
    }
});

test('a server that hangs is retried every 30 seconds and left alone in the end', () => {
    const harness = startPlaying({withHls: false, withHlsSource: false});
    harness.audio.dispatch('waiting');
    harness.advance(20000);
    harness.audio.dispatch('waiting');

    assert.deepEqual(timeLoads(harness, 120), [10, 40, 70, 100]);

    harness.button.click();

    assert.deepEqual(timeLoads(harness, 60), [30, 60]);

    harness.advance(60 * 60 * 1000);

    assert.equal(harness.audio.paused, true);
    assert.deepEqual(timeLoads(harness, 60 * 60), []);
});

test('sound that returns in a hidden tab wakes the metadata as well', () => {
    const harness = startPlaying();
    harness.document.hidden = true;
    dropConnection(harness);
    harness.advance(31000);
    const sockets = harness.FakeWebSocket.instances;
    sockets.at(-1).close();
    harness.advance(60000);
    const attempts = sockets.length;
    harness.audio.dispatch('playing');

    assert.equal(sockets.length, attempts + 1);
});

test('HLS that stalls without an error falls back to Icecast', () => {
    const harness = startPlaying();
    const hls = harness.FakeHls.instances[0];
    harness.audio.dispatch('waiting');
    harness.advance(20000);
    harness.audio.dispatch('playing');
    harness.advance(60000);

    assert.equal(hls.destroyCalls, 0);

    harness.audio.dispatch('waiting');
    harness.advance(30000);

    assert.equal(hls.destroyCalls, 1);
    assert.deepEqual(harness.audio.sources.map((source) => source.type), ['audio/aac', 'audio/mpeg']);
});

test('HLS keeps waiting for the connection while the browser is offline', () => {
    const harness = startPlaying();
    harness.navigator.onLine = false;
    harness.audio.dispatch('waiting');
    harness.advance(5 * 60 * 1000);
    harness.navigator.onLine = true;
    harness.window.dispatch('online');
    harness.advance(1000);
    harness.audio.dispatch('playing');

    assert.equal(harness.FakeHls.instances[0].destroyCalls, 0);
    assert.equal(label(harness), 'Pauzeer');
});

test('a pending retry does not wait for its timer once the browser is online or the page visible', () => {
    const wakeUps = [
        (harness) => harness.window.dispatch('online'),
        (harness) => harness.document.dispatch('visibilitychange')
    ];

    for (const wakeUp of wakeUps) {
        const icecast = startPlaying();
        dropConnection(icecast);
        icecast.advance(100000);
        const loads = icecast.audio.loadCalls;
        wakeUp(icecast);

        assert.equal(icecast.audio.loadCalls, loads + 1);

        const stalled = startPlaying();
        stalled.audio.dispatch('waiting');
        stalled.advance(20000);
        wakeUp(stalled);
        const [hls] = stalled.FakeHls.instances;

        assert.equal(hls.startLoadCalls, 2);

        stalled.advance(29000);

        assert.equal(hls.destroyCalls, 0);

        stalled.advance(1000);

        assert.equal(hls.destroyCalls, 1);

        const playing = startPlaying();
        wakeUp(playing);

        assert.equal(playing.FakeHls.instances[0].startLoadCalls, 1);
    }
});

test('a browser that refuses to play in the background is asked again once the page is visible', async () => {
    const harness = startPlaying();
    dropConnection(harness);
    harness.audio.unreachable = false;
    harness.audio.playError = Object.assign(new Error(), {name: 'NotAllowedError'});
    harness.advance(1000);
    await Promise.resolve();
    harness.audio.playError = null;
    const plays = harness.audio.playCalls;
    harness.document.dispatch('visibilitychange');

    assert.equal(harness.audio.playCalls, plays + 1);
});

test('HLS without Icecast is restarted instead of dropped', () => {
    const harness = startPlaying({withIcecast: false});
    const hls = harness.FakeHls.instances[0];
    dropConnection(harness);
    harness.audio.dispatch('waiting');
    harness.advance(30000);

    assert.equal(hls.destroyCalls, 0);
    assert.equal(hls.startLoadCalls, 2);
});
