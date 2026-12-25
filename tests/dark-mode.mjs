import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const [head, site] = ['dark-mode', 'site'].map((name) =>
    readFileSync(new URL(`../static/${name}.js`, import.meta.url), 'utf8'));

for (const [stored, systemDark, dark] of [
    [{}, true, true],
    [{}, false, false],
    [{theme: 'dark'}, false, true],
    [{theme: 'light'}, true, false],
    ['blocked', true, true],
]) {
    test(`stored ${JSON.stringify(stored)}, system ${systemDark ? 'dark' : 'light'}`, () => {
        const classes = new Set();
        const buttons = ['dark', 'light'].map((theme) => ({dataset: {theme}}));
        const page = vm.createContext({
            matchMedia: (query) => ({matches: query === '(prefers-color-scheme: dark)' && systemDark}),
            get localStorage() {
                if (stored === 'blocked') throw new Error('SecurityError');
                return stored;
            },
            document: {
                documentElement: {classList: {
                    toggle: (name, on) => (on ? classes.add(name) : classes.delete(name)),
                }},
                querySelectorAll: (selector) => (selector === '[data-theme]' ? buttons : []),
            },
        });

        vm.runInContext(head, page);
        assert.equal(classes.has('dark'), dark, 'before the first paint');
        vm.runInContext(site, page);
        assert.equal(classes.has('dark'), dark, 'after site.js');

        for (const button of buttons) {
            button.onclick();
            assert.equal(classes.has('dark'), button.dataset.theme === 'dark');
            if (stored !== 'blocked') assert.equal(stored.theme, button.dataset.theme);
        }
    });
}
