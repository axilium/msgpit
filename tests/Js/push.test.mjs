/**
 * Tests for the push preview and the push app form. What matters is that a target reads right,
 * that the lock screen says "now" the way iOS does, that a data-only push shows nothing, and
 * that a wrong icon is refused before it is sent.
 *
 * Run with: fin exec node tests/Js/push.test.mjs
 */

import assert from 'node:assert/strict';
import test from 'node:test';

import {
    appColour, appFor, appInitial, dataValue, describeTarget, formatDuration, payloadUsage, pushFacts, pushHeadline,
    quietEffects, relativeTime, renderPhone, requestBody, shortenToken,
} from '../../public/ui/push.js';
import {iconProblem, pushAppPayload} from '../../public/ui/pushsettings.js';
import {pushRows, renderPushAppList, renderSettings} from '../../public/ui/settings.js';

const push = (meta = {}, extra = {}) => ({
    id: 'm1',
    channel: 'push',
    provider: 'apns',
    from: 'com.example.app',
    to: 'abcdef0123456789abcdef0123456789',
    body: 'Your shift starts at 08:00',
    createdAt: '2026-12-05T10:00:00Z',
    meta: {app: 'com.example.app', title: 'Reminder', body: 'Your shift starts at 08:00', silent: false, data: {}, ...meta},
    ...extra,
});

test('a long token keeps both ends, a short one stays whole', () => {
    assert.equal(shortenToken('abcdef0123456789abcdef0123456789'), 'abcdef01…23456789');
    assert.equal(shortenToken('short-token'), 'short-token');
});

test('a target says whether it is a device, a topic or a condition', () => {
    assert.deepEqual(describeTarget('topic:news'), {kind: 'topic', value: 'news', short: 'topic news'});
    assert.equal(describeTarget("condition:'a' in topics").kind, 'condition');
    assert.equal(describeTarget('fcm-token-abc123').kind, 'token');
});

test('the time on a notification reads like iOS', () => {
    const now = new Date('2026-12-05T12:00:00Z');

    assert.equal(relativeTime('2026-12-05T11:59:30Z', now), 'now');
    assert.equal(relativeTime('2026-12-05T11:55:00Z', now), '5m ago');
    assert.equal(relativeTime('2026-12-05T09:00:00Z', now), '3h ago');
    // A clock a little ahead of the server is still "now", not a negative age.
    assert.equal(relativeTime('2026-12-05T12:00:05Z', now), 'now');
});

test('an app without an icon gets a stable colour and a letter', () => {
    assert.equal(appColour('com.example.app'), appColour('com.example.app'));
    assert.notEqual(appColour('com.example.app'), appColour('com.example.other'));
    assert.equal(appInitial('solvidi'), 'S');
    assert.equal(appInitial('  42 apps'), '4');
    assert.equal(appInitial(''), '?');
});

test('the app comes from the list when known, and from the message otherwise', () => {
    const known = {id: 'com.example.app', name: 'Example', derivedName: 'App', icon: null, messages: 2};

    assert.equal(appFor(push(), [known]).name, 'Example');
    assert.equal(appFor(push(), []).name, 'com.example.app');
});

test('the payload meter warns near the limit and flags going over it', () => {
    assert.equal(payloadUsage(1000, 4096).tone, 'ok');
    assert.equal(payloadUsage(3500, 4096).tone, 'warn');
    assert.equal(payloadUsage(5000, 4096).tone, 'over');
});

test('a data-only push has no headline and no notification on the lock screen', () => {
    const silent = push({silent: true, title: '', body: ''}, {body: ''});
    const html = renderPhone(silent, appFor(silent));

    assert.equal(pushHeadline(silent), null);
    assert.doesNotMatch(html, /phone-notification/);
    assert.match(html, /Data-only: the app receives this in the background/);
});

test('the notification shows title, subtitle, body, badge and image, escaped', () => {
    const message = push({subtitle: 'Tomorrow', badge: 3, image: 'https://example.test/a.png', title: '<b>Hi</b>'});
    const html = renderPhone(message, appFor(message), new Date('2026-12-05T10:00:10Z'));

    assert.match(html, /&lt;b&gt;Hi&lt;\/b&gt;/);
    assert.match(html, /phone-subtitle">Tomorrow/);
    assert.match(html, /phone-badge">3/);
    assert.match(html, /class="phone-image" src="https:\/\/example.test\/a.png"/);
    assert.match(html, />now</);
});

test('a localised push says the text is a key', () => {
    assert.match(renderPhone(push({localized: true}), appFor(push())), /localisation key/);
});

test('a data value that holds JSON is pretty-printed, anything else stays as it came', () => {
    assert.deepEqual(dataValue('{"a":1}'), {json: true, text: '{\n  "a": 1\n}'});
    assert.deepEqual(dataValue('123'), {json: false, text: '123'});
    assert.deepEqual(dataValue('hello'), {json: false, text: 'hello'});
    assert.deepEqual(dataValue(42), {json: true, text: '42'});
});

test('the payload is the body after the headers', () => {
    assert.equal(requestBody('POST /x HTTP/1.1\nHost: msgpit\n\n{"a":1}'), '{"a":1}');
    assert.equal(requestBody('GET /x HTTP/1.1'), '');
});

test('a badge-only push has no banner but says what it does', () => {
    const message = push({silent: false, title: '', body: '', badge: 3}, {body: ''});
    const html = renderPhone(message, appFor(message));

    assert.equal(pushHeadline(message), 'No banner, sets the badge to 3');
    assert.doesNotMatch(html, /phone-notification/);
    assert.doesNotMatch(html, /Data-only/);
    assert.match(html, /No banner: iOS sets the badge to 3\./);
    assert.deepEqual(quietEffects({sound: 'default', badge: 0}), ['clears the badge', 'plays the sound "default"']);
});

test('a time to live reads as a duration, apart from the APNs expiration', () => {
    assert.equal(formatDuration('3600s'), '1h');
    assert.equal(formatDuration('90061s'), '1d 1h 1m 1s');
    assert.equal(formatDuration('0s'), '0s');

    const facts = pushFacts(push({ttl: '86400s', mutableContent: true, contentAvailable: true, interruptionLevel: 'passive'}));

    assert.deepEqual(facts.find(([label]) => label === 'Time to live'), ['Time to live', '1d']);
    assert.equal(facts.some(([label]) => label === 'Expiration'), false);
    assert.ok(facts.some(([label]) => label === 'Mutable content'));
    assert.ok(facts.some(([label]) => label === 'Content available'));
    assert.deepEqual(facts.find(([label]) => label === 'Interruption level'), ['Interruption level', 'passive']);
});

test('facts leave out what the push did not set', () => {
    const labels = pushFacts(push({priority: 'high', badge: 0})).map(([label]) => label);

    assert.deepEqual(labels, ['Platform', 'App id', 'Priority', 'Badge']);
});

test('an icon is refused for its type or size before it is sent', () => {
    assert.match(iconProblem({type: 'image/gif', size: 10}), /PNG, JPEG, WebP or SVG/);
    assert.match(iconProblem({type: 'image/png', size: 300 * 1024}), /300 KB/);
    assert.equal(iconProblem({type: 'image/png', size: 1024}), null);
});

test('an empty name resets it, and an untouched icon stays out of the request', () => {
    assert.deepEqual(pushAppPayload({name: '  '}), {name: null});
    assert.deepEqual(pushAppPayload({name: ' Shifts ', icon: ''}), {name: 'Shifts', icon: null});
    assert.deepEqual(pushAppPayload({name: 'Shifts', icon: 'data:image/png;base64,AA'}), {name: 'Shifts', icon: 'data:image/png;base64,AA'});
});

test('the push tab lists apps and the urls to send to', () => {
    const providers = [
        {id: 'fcm', channels: ['push'], baseUrl: 'http://msgpit:8080/fcm', tokenUrl: 'http://msgpit:8080/fcm/token'},
        {id: 'apns', channels: ['push'], baseUrl: 'http://msgpit:8080/apns'},
        {id: 'spryng', channels: ['sms'], baseUrl: 'http://msgpit:8080/spryng/v2'},
    ];
    const apps = [{id: 'com.example.app', name: 'Example', derivedName: 'App', icon: null, messages: 3}];

    assert.deepEqual(pushRows(providers).map(([label]) => label), ['fcm base url', 'fcm token url', 'apns base url']);
    assert.match(renderPushAppList(apps, 'com.example.app'), /data-select-app="com.example.app" aria-current="true"/);

    const html = renderSettings({tab: 'push', pushApps: apps, app: 'com.example.app', providers, hooks: [], scenarios: []});

    assert.match(html, /data-push-app-form/);
    assert.match(html, /HTTP\/1\.1/);
});
