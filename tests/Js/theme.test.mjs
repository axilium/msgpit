import assert from 'node:assert/strict';
import test from 'node:test';
import {nextTheme, resolveTheme, storedTheme} from '../../public/ui/theme.js';

const storage = (value) => ({getItem: () => value, setItem: () => {}});

test('auto follows the system, an explicit choice ignores it', () => {
    assert.equal(resolveTheme('auto', true), 'dark');
    assert.equal(resolveTheme('auto', false), 'light');
    assert.equal(resolveTheme('light', true), 'light');
    assert.equal(resolveTheme('dark', false), 'dark');
});

test('an unknown or missing stored value means auto', () => {
    assert.equal(storedTheme(storage('dark')), 'dark');
    assert.equal(storedTheme(storage('sepia')), 'auto');
    assert.equal(storedTheme(storage(null)), 'auto');
    assert.equal(storedTheme({getItem: () => { throw new Error('denied'); }}), 'auto');
});

test('the button walks auto, light, dark and round again', () => {
    assert.equal(nextTheme('auto'), 'light');
    assert.equal(nextTheme('light'), 'dark');
    assert.equal(nextTheme('dark'), 'auto');
});
