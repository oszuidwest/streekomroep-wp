import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const read = (file) => readFileSync(new URL(`../static/${file}`, import.meta.url), 'utf8');
const blocked = () => {
    throw new Error('SecurityError');
};

/** Runs the head script and then site.js, as a page load does. */
function load({storage, systemDark}) {
    const classes = new Set();
    const buttons = {
        light: {dataset: {theme: 'light'}},
        dark: {dataset: {theme: 'dark'}},
    };
    const context = vm.createContext({
        matchMedia: () => ({matches: systemDark}),
        addEventListener() {},
        document: {
            documentElement: {
                classList: {
                    contains: (name) => classes.has(name),
                    toggle: (name, force) => (force ? classes.add(name) : classes.delete(name)),
                },
            },
            getElementById: (id) => (id === 'themeLightBtn' ? buttons.light : buttons.dark),
            querySelectorAll: (selector) => (selector === '[data-theme]' ? Object.values(buttons) : []),
        },
    });
    Object.defineProperty(context, 'localStorage', {get: () => storage ?? blocked()});

    vm.runInContext(read('dark-mode.js'), context);
    const darkAtFirstPaint = classes.has('dark');
    vm.runInContext(read('site.js'), context);

    // Exactly one button shows: the one that leads to the other mode.
    const state = () => {
        assert.equal(buttons.light.hidden, !classes.has('dark'));
        assert.equal(buttons.dark.hidden, classes.has('dark'));
        return classes.has('dark');
    };
    assert.equal(state(), darkAtFirstPaint);

    return {darkAtFirstPaint, click: (theme) => (buttons[theme].onclick(), state())};
}

test('the stored choice wins from the system preference, before the first paint', () => {
    for (const systemDark of [true, false]) {
        assert.equal(load({storage: {}, systemDark}).darkAtFirstPaint, systemDark);
        assert.equal(load({storage: {theme: 'dark'}, systemDark}).darkAtFirstPaint, true);
        assert.equal(load({storage: {theme: 'light'}, systemDark}).darkAtFirstPaint, false);
    }
});

test('a choice applies at once and is stored', () => {
    const storage = {};
    const page = load({storage, systemDark: false});
    assert.equal(page.click('dark'), true);
    assert.equal(storage.theme, 'dark');
    assert.equal(page.click('light'), false);
    assert.equal(storage.theme, 'light');
});

test('blocked storage follows the system preference and the buttons still work', () => {
    for (const systemDark of [true, false]) {
        const page = load({storage: null, systemDark});
        assert.equal(page.darkAtFirstPaint, systemDark);
        assert.equal(page.click('dark'), true);
        assert.equal(page.click('light'), false);
    }
});
