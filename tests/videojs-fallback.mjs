import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const fallbackSource = readFileSync(new URL('../static/videojs-fallback.js', import.meta.url), 'utf8');

test('native controls go as the players are parsed and return only for an undefined player', () => {
    const onDemand = {
        controls: true,
        matches: (selector) => selector === ':is(video-player, live-video-player):defined video',
    };
    const live = {controls: true, matches: () => false};
    let parsed = [];
    let mutated;
    const events = new EventTarget();
    const fakeDocument = {
        documentElement: {},
        querySelectorAll: () => parsed.filter((video) => video.controls),
    };
    class FakeObserver {
        constructor(callback) {
            mutated = callback;
        }
        observe(root, options) {
            assert.equal(root, fakeDocument.documentElement);
            assert.deepEqual({...options}, {childList: true, subtree: true});
        }
        disconnect() {}
    }
    vm.runInNewContext(fallbackSource, {
        document: fakeDocument,
        MutationObserver: FakeObserver,
        addEventListener: events.addEventListener.bind(events),
    });

    parsed = [onDemand, live];
    mutated();
    assert.ok(!onDemand.controls);
    assert.ok(!live.controls);

    // Video.js defined video-player, but live-video.js failed to load.
    events.dispatchEvent(new Event('DOMContentLoaded'));
    assert.ok(!onDemand.controls);
    assert.ok(live.controls);
});
