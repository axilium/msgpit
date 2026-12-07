import assert from 'node:assert/strict';
import test from 'node:test';
import {buildTree, collapsedChannels, emailDomain, groupOf, matchesFilter, toggleCollapsed} from '../../public/ui/sidebar.js';

const message = (channel, fields = {}) => ({channel, provider: 'p', read: true, from: null, to: '', ...fields});

test('an email is grouped by the domain of its sender', () => {
    assert.equal(emailDomain('GitHub <noreply@GitHub.com>'), 'github.com');
    assert.equal(emailDomain('a@b.example'), 'b.example');
    assert.equal(emailDomain(null), '(no sender)');
});

test('each channel groups by what a person looks for', () => {
    assert.equal(groupOf(message('sms', {from: 'Acme'})), 'Acme');
    assert.equal(groupOf(message('push', {from: 'com.solvidi.app'})), 'com.solvidi.app');
    assert.equal(groupOf(message('webhook', {to: 'stripe', from: '10.0.0.1'})), 'stripe');
    assert.equal(groupOf(message('email', {from: 'x@mail.example'})), 'mail.example');
    assert.equal(groupOf(message('sms')), '(no sender)');
});

test('the tree keeps a fixed channel order and counts unread per group', () => {
    const tree = buildTree([
        message('webhook', {to: 'demo'}),
        message('push', {from: 'b.app', provider: 'apns', read: false}),
        message('push', {from: 'a.app', provider: 'fcm'}),
        message('push', {from: 'b.app', provider: 'apns'}),
    ]);

    assert.deepEqual(tree.map((channel) => channel.id), ['push', 'webhook']);
    assert.deepEqual(tree[0].groups.map((group) => [group.name, group.total, group.unread, group.providers]), [
        ['a.app', 1, 0, ['fcm']],
        ['b.app', 2, 1, ['apns']],
    ]);
    assert.equal(tree[0].unread, 1);
});

test('an available channel shows while empty, and configured hooks show without requests', () => {
    const tree = buildTree([], {available: ['sms'], extraGroups: {webhook: ['stripe']}});

    assert.deepEqual(tree.map((channel) => [channel.id, channel.total, channel.groups.map((group) => group.name)]), [
        ['sms', 0, []],
        ['webhook', 0, ['stripe']],
    ]);
});

test('a filter on a channel and a group narrows to both', () => {
    const push = message('push', {from: 'a.app'});

    assert.equal(matchesFilter(push, {channel: '', group: ''}), true);
    assert.equal(matchesFilter(push, {channel: 'push', group: 'a.app'}), true);
    assert.equal(matchesFilter(push, {channel: 'push', group: 'b.app'}), false);
    assert.equal(matchesFilter(push, {channel: 'sms', group: ''}), false);
});

test('collapsing a channel is remembered', () => {
    const values = new Map();
    const storage = {getItem: (key) => values.get(key) ?? null, setItem: (key, value) => values.set(key, value)};

    toggleCollapsed('push', storage);
    assert.deepEqual([...collapsedChannels(storage)], ['push']);

    toggleCollapsed('push', storage);
    assert.deepEqual([...collapsedChannels(storage)], []);
});
