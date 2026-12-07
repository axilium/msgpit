/**
 * Tests for the settings page and the hook form. What matters is what goes to the API (integers,
 * a secret left out to keep the stored one) and that a summary line says what a hook does.
 *
 * Run with: fin exec node tests/Js/settings.test.mjs
 */

import assert from 'node:assert/strict';
import test from 'node:test';

import {forwardVariable, hookPayload, renderHookSettings} from '../../public/ui/hooksettings.js';
import {configRows, hookSummaryLine, mailRows, readableScenario, renderSettings, settingsTab, smsRows} from '../../public/ui/settings.js';

const fields = (overrides = {}) => ({
    status: '200',
    contentType: 'application/json',
    body: '{}',
    delay: '0',
    cors: false,
    forwardUrl: '',
    signatureEnabled: false,
    header: '',
    algorithm: 'sha256',
    encoding: 'hex',
    prefix: '',
    secret: '',
    ...overrides,
});

const hook = (settings = {}, extra = {}) => ({
    name: 'demo',
    url: 'http://msgpit:8080/hook/demo',
    settings: {
        status: 200, contentType: 'application/json', body: '{}', delay: 0, cors: false, forwardUrl: null, signature: null,
        ...settings,
    },
    environmentForwardUrl: null,
    requests: 2,
    ...extra,
});

test('numbers go to the API as integers', () => {
    const payload = hookPayload(fields({status: ' 503 ', delay: '5'}));

    assert.equal(payload.status, 503);
    assert.equal(payload.delay, 5);
});

test('something that is not a number goes as typed, so the API can say what is wrong', () => {
    assert.equal(hookPayload(fields({status: 'abc'})).status, 'abc');
    assert.equal(hookPayload(fields({status: ''})).status, '');
});

test('an empty forward url switches forwarding off', () => {
    assert.equal(hookPayload(fields({forwardUrl: '  '})).forwardUrl, null);
    assert.equal(hookPayload(fields({forwardUrl: ' http://web/hooks '})).forwardUrl, 'http://web/hooks');
});

test('a signature that is switched off is sent as null', () => {
    assert.equal(hookPayload(fields({header: 'X-Sig', secret: 'shh'})).signature, null);
});

test('an empty secret is left out, which keeps the stored one', () => {
    const signature = hookPayload(fields({signatureEnabled: true, header: ' X-Sig ', prefix: 'sha256='})).signature;

    assert.deepEqual(signature, {header: 'X-Sig', algorithm: 'sha256', encoding: 'hex', prefix: 'sha256='});
    assert.equal(hookPayload(fields({signatureEnabled: true, secret: 'shh'})).signature.secret, 'shh');
});

test('the forward variable is the one the receiver reads', () => {
    assert.equal(forwardVariable('mollie-test'), 'MSGPIT_HOOK_MOLLIE_TEST_FORWARD');
});

test('the form never shows a stored secret, only that there is one', () => {
    const html = renderHookSettings(hook({signature: {header: 'X-Sig', algorithm: 'sha1', encoding: 'base64', prefix: '', secretSet: true}}));

    assert.match(html, /name="secret" type="password"[^>]*\n?\s*placeholder="unchanged"/);
    assert.match(html, /<option value="sha1" selected>/);
    assert.match(html, /<option value="base64" selected>/);
    assert.doesNotMatch(html, /<fieldset class="form-grid" disabled>/);
});

test('the form escapes what it shows', () => {
    const html = renderHookSettings(hook({body: '</textarea><script>'}));

    assert.match(html, /&lt;\/textarea&gt;&lt;script&gt;/);
});

test('scenario names read as words', () => {
    assert.equal(readableScenario('InvalidNumber'), 'Invalid number');
    assert.equal(readableScenario('ServerError'), 'Server error');
});

test('the summary line names what differs from a plain 200', () => {
    assert.equal(hookSummaryLine(hook()), '200');
    assert.equal(
        hookSummaryLine(hook({status: 503, delay: 5, forwardUrl: 'http://web', signature: {header: 'X'}})),
        '503 · 5s delay · forwards · signed',
    );
    assert.equal(hookSummaryLine(hook({}, {environmentForwardUrl: 'http://web'})), '200 · forwards');
});

const config = {
    database: '/data/msgpit.sqlite', maxMessages: 1000, providers: null, dns: false, spamAssassin: null,
    hookForwards: [{variable: 'MSGPIT_HOOK_DEMO_FORWARD', url: 'http://web'}], scenario: null,
};

const byVariable = (rows) => Object.fromEntries(rows.map(([, value, variable]) => [variable, value]));

test('configuration keeps only what is general', () => {
    const rows = byVariable(configRows({config, version: 'dev'}));

    assert.deepEqual(Object.keys(rows), ['MSGPIT_DB', 'MSGPIT_MAX_MESSAGES', 'MSGPIT_PROVIDERS', 'null']);
    assert.equal(rows.MSGPIT_PROVIDERS, 'all');
});

test('the sms tab names the delivery report variables of sms providers only', () => {
    const rows = byVariable(smsRows([
        {id: 'spryng', channels: ['sms'], deliveryReports: true, deliveryReportUrl: null, deliveryReportHeader: 'X-Token'},
        {id: 'fcm', channels: ['push'], deliveryReports: true, deliveryReportUrl: 'http://web', deliveryReportHeader: null},
    ]));

    assert.deepEqual(rows, {MSGPIT_SPRYNG_DLR_URL: null, MSGPIT_SPRYNG_DLR_HEADER: 'X-Token'});
});

test('the mail tab says what is off rather than leaving it blank', () => {
    const rows = byVariable(mailRows({config, smtp: null}));

    assert.equal(rows['MSGPIT_SMTP, MSGPIT_SMTP_PORT'], 'off');
    assert.equal(rows.MSGPIT_SPAMASSASSIN, 'not set: no spam score');
    assert.equal(rows.MSGPIT_DNS, 'off');
});

test('the old failures link lands on the sms tab, and anything unknown on the first', () => {
    assert.equal(settingsTab('failures'), 'sms');
    assert.equal(settingsTab('mail'), 'mail');
    assert.equal(settingsTab('nonsense'), 'sms');
});

test('with several sms providers the failure switch says it is shared', () => {
    const html = renderSettings({
        tab: 'sms',
        providers: [
            {id: 'spryng', channels: ['sms'], errorScenarios: true},
            {id: 'twilio', channels: ['sms', 'whatsapp'], errorScenarios: true},
            {id: 'fcm', channels: ['push'], errorScenarios: true},
        ],
        scenarios: [{scenario: 'ServerError', recipient: '+31600000004', description: 'Broke.'}],
        armed: 'ServerError',
    });

    assert.match(html, /one switch for all of spryng, twilio:/);
    assert.match(html, /data-scenario="ServerError" aria-pressed="true"/);
    assert.match(html, /\+31600000004/);
});

test('every tab renders', () => {
    for (const tab of ['sms', 'mail', 'push', 'hooks', 'configuration']) {
        const html = renderSettings({
            tab, hooks: [], providers: [], scenarios: [], armed: null,
            endpoints: {config, providers: [], smtp: {host: 'msgpit', port: 1025}, version: 'dev'},
        });

        assert.match(html, new RegExp(`data-settings-tab="${tab}" aria-selected="true"`));
    }
});

test('a draft hook shows up in the list until it is saved', () => {
    const html = renderSettings({tab: 'hooks', hooks: [hook()], selected: 'fresh', draft: hook({}, {name: 'fresh', requests: 0})});

    assert.match(html, /data-select-hook="fresh" aria-current="true"/);
    assert.match(html, /Not saved yet/);
});
