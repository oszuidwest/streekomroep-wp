import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const fallbackSource = readFileSync(new URL('../static/videojs-fallback.js', import.meta.url), 'utf8');

function nativeVideo(playerTag) {
    const attributes = new Set(['controls']);
    return {
        attributes,
        closest: () => ({localName: playerTag}),
        removeAttribute: (name) => attributes.delete(name),
        setAttribute: (name) => attributes.add(name),
    };
}

test('native controls go as the players are parsed and return only for an undefined player', () => {
    const onDemand = nativeVideo('video-player');
    const live = nativeVideo('live-video-player');
    let parsed = [];
    let mutated;
    let loaded;
    const fakeDocument = {
        documentElement: {},
        querySelectorAll: () => parsed.filter((video) => video.attributes.has('controls')),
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
    const fakeCustomElements = {get: (tag) => (tag === 'video-player' ? class {} : undefined)};
    vm.runInNewContext(fallbackSource, {
        document: fakeDocument,
        MutationObserver: FakeObserver,
        addEventListener: (event, listener) => {
            assert.equal(event, 'DOMContentLoaded');
            loaded = listener;
        },
        customElements: fakeCustomElements,
    });

    parsed = [onDemand, live];
    mutated();
    assert.ok(!onDemand.attributes.has('controls'));
    assert.ok(!live.attributes.has('controls'));

    // Video.js defined video-player, but live-video.js failed to load.
    loaded();
    assert.ok(!onDemand.attributes.has('controls'));
    assert.ok(live.attributes.has('controls'));
});
