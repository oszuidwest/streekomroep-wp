import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const playerSource = readFileSync(new URL('../static/fm-live.js', import.meta.url), 'utf8');

class FakeEventTarget {
    constructor() {
        this.listeners = new Map();
    }

    addEventListener(type, listener, capture = false) {
        const listeners = this.listeners.get(type) || [];
        // A failed <source> does not bubble to the audio element.
        listeners.push(capture ? listener : (event) => event.target === this && listener(event));
        this.listeners.set(type, listeners);
    }

    dispatch(type, detail = {}) {
        const event = {target: this, ...detail};
        for (const listener of [...(this.listeners.get(type) || [])]) {
            listener(event);
        }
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
        this.paused = true;
        this.playCalls = 0;
        this.loadCalls = 0;
        this.textTracks = new FakeTextTracks();
        this.deferFirstPlay = deferFirstPlay;
        this.rejectFirstPlay = null;
    }

    querySelector(selector) {
        if (selector === 'source[type="application/x-mpegURL"]') {
            return this.sources.find((source) => source.type === 'application/x-mpegURL') || null;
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

    load() {
        this.loadCalls++;
        this.ended = false;
        this.error = null;
    }

    play() {
        this.playCalls++;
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

function createHarness({deferFirstPlay = false, withHls = true, withHlsSource = true, withIcecast = true} = {}) {
    const sources = [];
    if (withHlsSource) {
        sources.push({src: 'https://radio.example/live.m3u8', type: 'application/x-mpegURL'});
    }
    if (withIcecast) {
        sources.push(
            {src: 'https://radio.example/live.aac', type: 'audio/aac'},
            {src: 'https://radio.example/live.mp3', type: 'audio/mpeg'}
        );
    }

    const audio = new FakeAudio(sources, {deferFirstPlay});
    const title = {textContent: 'ZuidWest FM'};
    const artist = {textContent: 'In heel West-Brabant'};
    const playIcon = {hidden: false};
    const pauseIcon = {hidden: true};
    const button = new FakeEventTarget();
    button.attributes = new Map();
    button.label = () => button.attributes.get('aria-label');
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
        static Events = {ERROR: 'error'};
        static instances = [];
        static isSupported() {
            return true;
        }

        constructor() {
            this.listeners = new Map();
            this.destroyCalls = 0;
            this.stopLoadCalls = 0;
            FakeHls.instances.push(this);
        }

        on(type, listener) {
            this.listeners.set(type, listener);
        }

        fail(fatal = true) {
            this.listeners.get(FakeHls.Events.ERROR)(FakeHls.Events.ERROR, {fatal});
        }

        loadSource(url) {
            this.url = url;
        }

        attachMedia(media) {
            media.setAttribute('src', 'blob:https://radio.example/revoked');
        }

        stopLoad() {
            this.stopLoadCalls++;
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

function startPlaying(options) {
    const harness = createHarness(options);
    harness.button.click();
    harness.audio.dispatch('playing');
    return harness;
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

    hls.fail(false);
    assert.equal(harness.audio.playCalls, 1);
    hls.fail();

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

    hls.fail();

    assert.equal(harness.title.textContent, 'ZuidWest FM');
    assert.equal(harness.artist.textContent, 'In heel West-Brabant');
    assert.equal(harness.FakeWebSocket.instances.length, 2);

    harness.FakeWebSocket.instances[1].message({artist: 'Nieuwe artiest', title: 'Nieuwe titel'});

    assert.equal(harness.title.textContent, 'Nieuwe titel');
    assert.equal(harness.artist.textContent, 'Nieuwe artiest');
});

test('native HLS takes over valid ID3 metadata and falls back on playback errors', () => {
    const harness = startPlaying({withHls: false});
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
    assert.equal(harness.button.label(), 'Pauzeer');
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

test('an aborted older play promise cannot cancel recovered playback', async () => {
    const harness = createHarness({deferFirstPlay: true});
    harness.button.click();
    const hls = harness.FakeHls.instances[0];

    hls.fail();
    assert.equal(harness.audio.playCalls, 2);
    harness.audio.rejectFirstPlay(new DOMException('Aborted', 'AbortError'));
    await Promise.resolve();

    assert.equal(harness.audio.paused, false);
    assert.equal(harness.button.label(), 'Pauzeer');
});

for (const action of ['user', 'system']) {
    test(`a fatal HLS error after a ${action} pause cannot restart playback`, () => {
        const {audio, button, FakeHls} = createHarness();
        button.click();
        const hls = FakeHls.instances[0];
        if (action === 'user') {
            button.click();
        } else {
            audio.pause();
        }

        hls.fail();

        assert.equal(hls.stopLoadCalls, 1);
        // The system only keeps its play button while the element still holds the stream.
        assert.equal(hls.destroyCalls, 0);
        assert.equal(audio.playCalls, 1);
        assert.equal(audio.paused, true);
        assert.equal(button.label(), 'Luister live');
    });
}

test('a late HLS error after a media element error cannot restart playback', () => {
    const harness = createHarness({withIcecast: false});
    harness.button.click();
    const hls = harness.FakeHls.instances[0];
    harness.audio.paused = true;
    harness.audio.dispatch('error');
    assert.equal(hls.stopLoadCalls, 1);

    hls.fail();

    assert.equal(harness.audio.playCalls, 1);
    assert.equal(harness.audio.paused, true);
    assert.equal(harness.button.label(), 'Luister live');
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
    assert.equal(harness.button.label(), 'Luister live');
});

test('a browser that rejects the HLS source moves on to Icecast by itself', () => {
    const {artist, audio, button, FakeWebSocket, title} = createHarness({withHls: false});
    const [hlsSource, , lastSource] = audio.sources;
    const socket = FakeWebSocket.instances[0];
    socket.message({artist: 'WebSocket-artiest', title: 'WebSocket-titel'});

    button.click();
    assert.deepEqual(audio.sources.map((source) => source.type), ['application/x-mpegURL', 'audio/aac', 'audio/mpeg']);
    audio.dispatch('error', {target: hlsSource});

    assert.equal(button.label(), 'Pauzeer');
    assert.equal(socket.closed, false);
    assert.equal(title.textContent, 'WebSocket-titel');
    assert.equal(artist.textContent, 'WebSocket-artiest');

    audio.dispatch('error', {target: lastSource});

    // Icecast has already had its turn.
    assert.equal(audio.playCalls, 1);
    assert.equal(button.label(), 'Luister live');

    const hlsOnly = createHarness({withHls: false, withIcecast: false});
    hlsOnly.button.click();
    hlsOnly.audio.dispatch('error', {target: hlsOnly.audio.sources[0]});
    assert.equal(hlsOnly.button.label(), 'Luister live');
});

test('a pause and resume by the system keeps the metadata and updates the button', () => {
    const harness = startPlaying({withHls: false, withHlsSource: false});
    harness.FakeWebSocket.instances[0].message({
        artist: 'Testartiest',
        title: 'Testtitel'
    });

    harness.audio.pause();

    assert.equal(harness.title.textContent, 'Testtitel');
    assert.equal(harness.artist.textContent, 'Testartiest');
    assert.equal(harness.button.label(), 'Luister live');

    harness.audio.play();
    harness.audio.dispatch('playing');

    assert.equal(harness.audio.playCalls, 2);
    assert.equal(harness.title.textContent, 'Testtitel');
    assert.equal(harness.artist.textContent, 'Testartiest');
    assert.equal(harness.button.label(), 'Pauzeer');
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
    const harness = startPlaying({withHls: false, withHlsSource: false});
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

test('a drop while online retries both servers until either one plays', () => {
    for (const seconds of [10, 180]) {
        const {audio, advance, button, FakeHls} = startPlaying();
        const failHls = () => FakeHls.instances.at(-1).fail();
        let down = true;
        const attempts = [];
        const play = audio.play.bind(audio);
        audio.play = function () {
            const result = play();
            const onHls = Boolean(audio.getAttribute('src'));
            attempts.push(onHls ? 'HLS' : 'Icecast');
            if (!down) {
                audio.dispatch('playing');
            } else if (onHls) {
                failHls();
            } else {
                audio.sources.forEach((source) => audio.dispatch('error', {target: source}));
            }
            return result;
        };

        failHls();
        advance(seconds * 1000);
        assert.equal(button.label(), 'Pauzeer');
        assert.deepEqual(attempts.slice(0, 3), ['Icecast', 'HLS', 'Icecast']);
        down = false;
        const before = attempts.length;
        advance(60000);
        assert.equal(attempts.length, before + 1);
        assert.equal(button.label(), 'Pauzeer');
    }
});

test('every failed HLS attempt tries Icecast at once, not only the first', () => {
    const {audio, advance, FakeHls} = startPlaying();
    for (let i = 0; i < 4; i++) {
        FakeHls.instances[i].fail();
        assert.equal(audio.sources[0]?.type, 'audio/aac');
        audio.dispatch('error');
        advance(1000 * 2 ** i);
        assert.equal(FakeHls.instances.length, i + 2);
    }
});

test('one click or a lock screen stop cancels recovery even if already paused', () => {
    for (const action of ['click', 'pause', 'stop']) {
        const {audio, advance, button, mediaSession, window} = startPlaying({withHlsSource: false});
        audio.ended = true;
        audio.pause();
        assert.equal(button.label(), 'Pauzeer');
        assert.equal(mediaSession.playbackState, 'playing');
        assert.equal(button.querySelector('[data-play-icon="pause"]').hidden, false);
        if (action === 'click') {
            button.click();
        } else {
            mediaSession.actions.get(action)();
        }

        audio.dispatch('playing');
        audio.dispatch('waiting');
        audio.dispatch('error');
        window.dispatch('online');
        advance(60000);
        assert.equal(audio.playCalls, 1);
        assert.equal(button.label(), 'Luister live');
        assert.equal(mediaSession.playbackState, 'paused');
        assert.equal(button.querySelector('[data-play-icon="play"]').hidden, false);
        button.click();
        assert.equal(audio.playCalls, 2);
    }
});

test('brief bursts on Icecast do not prevent backoff or the final stop', () => {
    const {audio, advance, button} = startPlaying({withHlsSource: false});
    for (let i = 0; i < 40; i++) {
        advance(29999);
        audio.error = true;
        audio.dispatch('error');
        audio.pause();
        advance(Math.min(2 ** i, 30) * 1000 - 1);
        assert.equal(audio.playCalls, i + 1);
        advance(1);
        assert.equal(audio.playCalls, i + 2);
        audio.dispatch('playing');
    }
    audio.dispatch('error');
    advance(3600000);
    assert.equal(audio.playCalls, 41);
    assert.equal(button.label(), 'Luister live');
    button.click();
    assert.equal(audio.playCalls, 42);
    audio.dispatch('error');
    advance(1000);
    assert.equal(audio.playCalls, 43);
});

test('half a minute of sound makes the next drop start with a short delay', () => {
    const {audio, advance} = startPlaying({withHlsSource: false});
    for (const delay of [1000, 2000, 4000]) {
        audio.dispatch('error');
        advance(delay);
        audio.dispatch('playing');
    }
    advance(30000);
    // A closed stream can end with only a pause.
    audio.ended = true;
    audio.pause();
    advance(1000);
    assert.equal(audio.playCalls, 5);
});

test('a stall while offline returns to HLS as soon as the browser is online', () => {
    const {audio, advance, FakeHls, navigator, window} = startPlaying();
    navigator.onLine = false;
    audio.dispatch('waiting');
    advance(60000);
    assert.equal(audio.playCalls, 1);
    navigator.onLine = true;
    window.dispatch('online');
    assert.equal(audio.playCalls, 2);
    assert.equal(FakeHls.instances.length, 2);
});

test('a stalled native HLS stream gets 30 seconds, then Icecast, then HLS again', () => {
    const {audio, advance} = startPlaying({withHls: false});
    audio.dispatch('waiting');
    advance(20000);
    audio.dispatch('waiting');
    advance(9999);
    assert.equal(audio.playCalls, 1);
    advance(1);
    assert.equal(audio.sources[0].type, 'audio/aac');
    advance(30000);
    assert.equal(audio.sources[0].type, 'application/x-mpegURL');
    audio.dispatch('playing');
    advance(30000);
    audio.dispatch('error');
    assert.equal(audio.sources[0].type, 'audio/aac');
});

test('HLS alone handles first failure, replay and a long offline interval', () => {
    const {audio, advance, button, FakeHls, navigator, window} = createHarness({withIcecast: false});
    window.dispatch('online');
    assert.equal(audio.playCalls, 0);
    button.click();
    window.dispatch('online');
    assert.equal(audio.playCalls, 1);
    FakeHls.instances[0].fail();
    advance(60000);
    assert.equal(button.label(), 'Luister live');
    button.click();
    assert.equal(FakeHls.instances[1].url, 'https://radio.example/live.m3u8');

    audio.dispatch('playing');
    navigator.onLine = false;
    FakeHls.instances[1].fail();
    advance(3600000);
    assert.equal(audio.playCalls, 2);
    navigator.onLine = true;
    window.dispatch('online');
    assert.equal(audio.playCalls, 3);
    assert.equal(FakeHls.instances[2].url, 'https://radio.example/live.m3u8');
});

test('stale events cannot interrupt a fresh start after a quick stop', () => {
    const {audio, advance, button, FakeHls, mediaSession} = createHarness();
    button.click();
    button.click();
    button.click();
    audio.dispatch('pause');
    FakeHls.instances[0].fail();
    assert.equal(FakeHls.instances[1].url, 'https://radio.example/live.m3u8');
    audio.dispatch('playing');
    audio.dispatch('waiting');
    audio.dispatch('playing');
    mediaSession.actions.get('play')();
    advance(60000);
    assert.equal(audio.playCalls, 2);
    assert.equal(button.label(), 'Pauzeer');
});

test('a first start that is rejected gets one chance on Icecast', async () => {
    const {audio, advance, button} = createHarness({deferFirstPlay: true});
    button.click();
    audio.rejectFirstPlay(new DOMException('Unsupported source', 'NotSupportedError'));
    await Promise.resolve();
    assert.equal(audio.sources[0]?.type, 'audio/aac');
    audio.dispatch('error', {target: audio.sources[0]});
    assert.equal(button.label(), 'Pauzeer');
    advance(30000);
    assert.equal(button.label(), 'Luister live');
});

test('a blocked fallback needs a click instead of more automatic attempts', async () => {
    const {audio, advance, button, FakeHls} = startPlaying();
    audio.play = () => Promise.reject(new DOMException('Blocked', 'NotAllowedError'));
    FakeHls.instances[0].fail();
    await Promise.resolve();
    advance(60000);
    assert.equal(button.label(), 'Luister live');
    assert.equal(FakeHls.instances.length, 1);
});
