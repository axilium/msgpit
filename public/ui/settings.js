/**
 * The settings page, one tab per channel and one for what is general. Rendering only: app.js
 * fetches, binds and mounts the hook form into the card.
 */

import {renderAppIcon} from './pushsettings.js';
import {storedTheme, THEMES} from './theme.js';

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => (
    {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char]
));

export const HOOK_NAME = /^[A-Za-z0-9_-]{1,64}$/;

/** "InvalidNumber" reads as "Invalid number". */
export const readableScenario = (name) => {
    const spaced = String(name).replace(/([a-z0-9])([A-Z])/g, '$1 $2');

    return spaced.charAt(0) + spaced.slice(1).toLowerCase();
};

/** One line that says what a hook does differently from the defaults. */
export const hookSummaryLine = (hook) => {
    const settings = hook.settings;

    return [
        String(settings.status),
        settings.delay > 0 ? `${settings.delay}s delay` : null,
        settings.forwardUrl || hook.environmentForwardUrl ? 'forwards' : null,
        settings.signature ? 'signed' : null,
        settings.cors ? 'CORS' : null,
    ].filter((part) => part !== null).join(' · ');
};

/** A row is what it is, its value (null when unset) and the variable that sets it. */
export const configRows = ({config, version}) => [
    ['Database', config.database, 'MSGPIT_DB'],
    ['Messages kept', `${config.maxMessages}, the oldest are pruned beyond that`, 'MSGPIT_MAX_MESSAGES'],
    ['Providers', config.providers === null ? 'all' : config.providers.join(', '), 'MSGPIT_PROVIDERS'],
    ['Version', version, null],
];

export const smsRows = (providers) => providers
    .filter((provider) => provider.channels.includes('sms') && provider.deliveryReports)
    .flatMap((provider) => {
        const prefix = `MSGPIT_${provider.id.toUpperCase()}`;

        return [
            [`${provider.id} delivery report url`, provider.deliveryReportUrl, `${prefix}_DLR_URL`],
            [`${provider.id} delivery report header`, provider.deliveryReportHeader, `${prefix}_DLR_HEADER`],
        ];
    });

export const mailRows = ({config, smtp}) => [
    ['SMTP address', smtp ? `${smtp.host}:${smtp.port}` : 'off', 'MSGPIT_SMTP, MSGPIT_SMTP_PORT'],
    ['SpamAssassin', config.spamAssassin ?? 'not set: no spam score', 'MSGPIT_SPAMASSASSIN'],
    ['DNS checks in the deliverability report', config.dns ? 'on' : 'off', 'MSGPIT_DNS'],
];

/** Where an app sends its pushes, per provider, with the OAuth token url when it has one. */
export const pushRows = (providers) => providers
    .filter((provider) => provider.channels.includes('push'))
    .flatMap((provider) => [
        [`${provider.id} base url`, provider.baseUrl],
        ...(provider.tokenUrl ? [[`${provider.id} token url`, provider.tokenUrl]] : []),
    ]);

const readOnlyTable = (rows) => `
    <div class="table-scroll">
        <table class="settings-table">
            <thead><tr><th>Setting</th><th>Value</th><th>Variable</th></tr></thead>
            <tbody>
                ${rows.map(([label, value, variable]) => `
                    <tr>
                        <td>${escapeHtml(label)}</td>
                        <td>${value === null || value === '' ? '<span class="muted">not set</span>' : `<code>${escapeHtml(value)}</code>`}</td>
                        <td>${variable ? `<code>${escapeHtml(variable)}</code>` : ''}</td>
                    </tr>
                `).join('')}
            </tbody>
        </table>
    </div>
`;

export const renderHookList = (hooks, selected, draft = null) => {
    const items = hooks.map((hook) => `
        <li>
            <button type="button" data-select-hook="${escapeHtml(hook.name)}" aria-current="${hook.name === selected}">
                <span class="hook-list-name">${escapeHtml(hook.name)}</span>
                <span class="count">${hook.requests}</span>
                <span class="hook-list-summary">${escapeHtml(hookSummaryLine(hook))}</span>
            </button>
        </li>
    `);

    if (draft && !hooks.some((hook) => hook.name === draft.name)) {
        items.unshift(`
            <li>
                <button type="button" data-select-hook="${escapeHtml(draft.name)}" aria-current="${draft.name === selected}">
                    <span class="hook-list-name">${escapeHtml(draft.name)}</span>
                    <span class="hook-list-summary">not saved yet</span>
                </button>
            </li>
        `);
    }

    return items.length === 0
        ? '<p class="muted hook-list-empty">No hooks yet. Anything sent to the hook url creates one.</p>'
        : `<ul class="hook-list-items">${items.join('')}</ul>`;
};

const renderHooksTab = ({hooks, selected, draft, baseUrl, endpoints}) => {
    const forwards = endpoints?.config?.hookForwards ?? [];
    const hook = draft?.name === selected ? draft : hooks.find((candidate) => candidate.name === selected);

    return `
        <div class="settings-hooks">
            <div class="hook-list">
                <form class="new-hook" novalidate>
                    <input name="name" type="text" placeholder="New hook name" aria-label="New hook name"
                           spellcheck="false" autocomplete="off" pattern="[A-Za-z0-9_-]{1,64}">
                    <button type="submit" class="ghost">+ New hook</button>
                    <p class="form-error" role="alert" hidden></p>
                </form>
                <div data-hook-list>${renderHookList(hooks, selected, draft)}</div>
                ${forwards.length > 0 ? `
                    <h3>Forwards from the environment</h3>
                    <ul class="env-forwards">
                        ${forwards.map((forward) => `
                            <li><code>${escapeHtml(forward.variable)}</code><code>${escapeHtml(forward.url)}</code></li>
                        `).join('')}
                    </ul>
                    <p class="form-hint">Read-only. A forward url saved on the hook wins over these.</p>
                ` : ''}
            </div>
            ${hook ? `
                <div class="hook-card">
                    <div class="hook-card-head">
                        <h2>${escapeHtml(hook.name)}</h2>
                        <code>${escapeHtml(hook.url)}</code>
                        ${hook === draft ? '<p class="form-hint">Not saved yet: it joins the list once you save it.</p>' : ''}
                    </div>
                    <div data-hook-form></div>
                </div>
            ` : `
                <div class="hook-card hook-card-empty">
                    <p class="muted">Send anything to <code>${escapeHtml(baseUrl ?? '/hook/')}&lt;name&gt;</code>
                    and the hook shows up here, or name a new one to set it up first.</p>
                </div>
            `}
        </div>
    `;
};

const renderFailures = ({providers, scenarios, armed}) => {
    const able = providers.filter((provider) => provider.channels.includes('sms') && provider.errorScenarios);

    if (able.length === 0) {
        return '<p class="muted">None of the enabled sms providers can be made to fail on request.</p>';
    }

    const option = (value, label) => `
        <button type="button" data-scenario="${escapeHtml(value)}" aria-pressed="${(armed ?? '') === value}">${escapeHtml(label)}</button>
    `;

    const numbers = scenarios.filter((scenario) => scenario.recipient);

    return `
        <h3>Fail the next request</h3>
        <p class="settings-intro">
            One-shot: the next request gets this failure instead of being captured, and the one after
            it goes through again. Nothing is stored for the failed request.
            ${able.length > 1 ? `There is one switch for all of ${escapeHtml(able.map((provider) => provider.id).join(', '))}: whichever of them gets the next request fails.` : ''}
        </p>
        <div class="failure-row">
            <span class="failure-provider">${escapeHtml(able.map((provider) => provider.id).join(', '))}</span>
            <div class="switch" role="group" aria-label="Next request fails with">
                ${option('', 'Off')}${scenarios.map((scenario) => option(scenario.scenario, readableScenario(scenario.scenario))).join('')}
            </div>
        </div>
        ${numbers.length > 0 ? `
            <h3>Every time, by recipient</h3>
            <p class="settings-intro">Sending to one of these numbers fails that request, without arming anything.</p>
            <div class="table-scroll">
                <table class="settings-table">
                    <thead><tr><th>Recipient</th><th>Failure</th><th>What your app sees</th></tr></thead>
                    <tbody>
                        ${numbers.map((scenario) => `
                            <tr>
                                <td><code>${escapeHtml(scenario.recipient)}</code></td>
                                <td>${escapeHtml(readableScenario(scenario.scenario))}</td>
                                <td>${escapeHtml(scenario.description)}</td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
            </div>
        ` : ''}
    `;
};

const FROM_ENVIRONMENT = '<p class="settings-intro">From the environment, read-only. Change a variable and restart msgpit to change a value.</p>';

const renderSmsTab = (view) => {
    const rows = smsRows(view.providers);

    return `
        ${renderFailures(view)}
        ${rows.length > 0 ? `<h3>Delivery reports</h3>${FROM_ENVIRONMENT}${readOnlyTable(rows)}` : ''}
    `;
};

const renderMailTab = ({endpoints}) => `
    <h3>Sending mail to msgpit</h3>
    ${FROM_ENVIRONMENT}
    ${readOnlyTable(mailRows(endpoints))}
    <p class="form-hint">
        The container also answers to the network aliases <code>mail</code> and <code>mailpit</code>, so the
        sendmail setup Docksal ships with works unchanged.
    </p>
    <h3>Mail sent elsewhere</h3>
    <p class="settings-intro">
        A .eml file can be checked here too: use the Import .eml button above the messages, or drop the
        file anywhere on the window.
    </p>
`;

export const renderPushAppList = (apps, selected) => (apps.length === 0
    ? '<p class="muted hook-list-empty">No apps yet. The first push to arrive names one.</p>'
    : `<ul class="hook-list-items push-app-items">${apps.map((app) => `
        <li>
            <button type="button" data-select-app="${escapeHtml(app.id)}" aria-current="${app.id === selected}">
                ${renderAppIcon(app)}
                <span class="push-app-text">
                    <span class="hook-list-name">${escapeHtml(app.name)}</span>
                    <span class="hook-list-summary">${escapeHtml(app.id)}</span>
                </span>
                <span class="count">${app.messages}</span>
            </button>
        </li>
    `).join('')}</ul>`);

const renderPushTab = ({pushApps = [], app: selected, providers}) => {
    const app = pushApps.find((candidate) => candidate.id === selected);
    const rows = pushRows(providers);

    return `
        <h3>Apps</h3>
        <p class="settings-intro">
            A push names its app by id only. Give it a name and an icon here and the lock screen
            preview shows what the recipient would see.
        </p>
        ${pushApps.length === 0 ? `
            <p class="muted">No apps yet. Send a push to one of the urls below and its app shows up here.</p>
        ` : `
            <div class="settings-hooks">
                <div class="hook-list" data-push-app-list>${renderPushAppList(pushApps, selected)}</div>
                ${app ? `
                    <div class="hook-card">
                        <div class="hook-card-head">
                            <h2>${escapeHtml(app.name)}</h2>
                            <code>${escapeHtml(app.id)}</code>
                        </div>
                        <div data-push-app-form></div>
                    </div>
                ` : `
                    <div class="hook-card hook-card-empty">
                        <p class="muted">Pick an app to name it or give it an icon.</p>
                    </div>
                `}
            </div>
        `}
        ${rows.length > 0 ? `
            <h3>Sending pushes to msgpit</h3>
            <div class="table-scroll">
                <table class="settings-table">
                    <thead><tr><th>Endpoint</th><th>Url</th></tr></thead>
                    <tbody>
                        ${rows.map(([label, url]) => `<tr><td>${escapeHtml(label)}</td><td><code>${escapeHtml(url)}</code></td></tr>`).join('')}
                    </tbody>
                </table>
            </div>
        ` : ''}
        <p class="form-hint">
            APNs is answered over HTTP/1.1 here, so a client that insists on HTTP/2 will not connect.
            Only token authentication can be emulated: certificate authentication happens in the TLS
            handshake, which msgpit does not do.
        </p>
    `;
};

/** Kept in this browser, not in msgpit: someone else on the same instance may like it light. */
const renderTheme = () => `
    <h3>Theme</h3>
    <p class="settings-intro">Stored in this browser. Auto follows the system. The moon button in the top bar switches it too.</p>
    <div class="switch" role="group" aria-label="Theme">
        ${THEMES.map(({id, label}) => `<button type="button" data-set-theme="${id}" aria-pressed="${storedTheme() === id}">${label}</button>`).join('')}
    </div>
`;

const renderConfigurationTab = ({endpoints}) => `
    ${renderTheme()}
    <h3>Environment</h3>
    ${FROM_ENVIRONMENT}
    ${readOnlyTable(configRows(endpoints))}
`;

/** One entry per tab: adding one is a line here and a render function above. */
export const SETTINGS_TABS = [
    {id: 'sms', label: 'SMS', render: renderSmsTab},
    {id: 'mail', label: 'Mail', render: renderMailTab},
    {id: 'push', label: 'Push', render: renderPushTab},
    {id: 'hooks', label: 'Webhooks', render: renderHooksTab},
    {id: 'configuration', label: 'Configuration', render: renderConfigurationTab},
];

// Earlier links named the sms tab after what it held.
const TAB_ALIASES = {failures: 'sms'};

export const settingsTab = (id) => {
    const resolved = TAB_ALIASES[id] ?? id;

    return SETTINGS_TABS.some((tab) => tab.id === resolved) ? resolved : SETTINGS_TABS[0].id;
};

export const renderSettings = (view) => `
    <div class="settings-head">
        <div class="settings-title">
            <h1>Settings</h1>
            <button type="button" class="ghost settings-close" data-close-settings aria-label="Close settings">&#x2715;</button>
        </div>
        <div class="tabs" role="tablist">
            ${SETTINGS_TABS.map(({id, label}) => `
                <button type="button" role="tab" data-settings-tab="${id}" aria-selected="${view.tab === id}">
                    <span class="tab-label" data-label="${label}">${label}</span>
                </button>
            `).join('')}
        </div>
    </div>
    <div class="settings-body" role="tabpanel">
        ${SETTINGS_TABS.find((tab) => tab.id === view.tab).render(view)}
    </div>
`;
