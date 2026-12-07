import {renderMarkdown} from '/ui/markdown.js';
import {renderRawMessage} from '/ui/rawmessage.js';
import {renderHtmlSource} from '/ui/htmlsource.js';
import {forwardVariable, mountHookSettings} from '/ui/hooksettings.js';
import {HOOK_NAME, readableScenario, renderHookList, renderPushAppList, renderSettings, settingsTab} from '/ui/settings.js';
import {appColour, appFor, appInitial, dataValue, describeTarget, isPush, lockClock, lockDate, payloadUsage, pushFacts, pushHeadline, relativeTime, renderPhone, requestBody as pushBody} from '/ui/push.js';
import {mountPushAppSettings} from '/ui/pushsettings.js';
import {buildTree, collapsedChannels, matchesFilter, toggleCollapsed} from '/ui/sidebar.js';
import {applyTheme, followSystem, nextTheme, saveTheme, storedTheme, THEMES} from '/ui/theme.js';

const FALLBACK_POLL_MS = 2000;

// Often enough for the minute on the lock screen preview to roll over on time.
const LOCK_CLOCK_MS = 10_000;

/** A drag only keeps firing while it is over the window, so silence means it ended elsewhere. */
const DRAG_IDLE_MS = 400;

/**
 * The url says what you are looking at, so a refresh lands you back there: which message, which
 * tab, or which reference page. A bare tab name is still understood, since that is what the
 * earlier links looked like. A folder goes in front as `f/<channel>/<group>/`, its parts encoded
 * one by one because a group name is chosen by whoever sent the message.
 *
 * @return {{message: ?string, tab: ?string, doc: ?string, settings: ?{tab: string, hook: ?string}, folder: ?{channel: string, group: string}}}
 */
function readHash() {
    const raw = location.hash.slice(1);

    if (raw.startsWith('f/')) {
        const [, channel, group = '', ...rest] = raw.split('/');
        return {...readInboxHash(rest.join('/')), folder: {channel: decodeURIComponent(channel), group: decodeURIComponent(group)}};
    }

    return readInboxHash(raw);
}

function readInboxHash(raw) {
    const hash = decodeURIComponent(raw);
    const none = {message: null, tab: null, doc: null, settings: null, folder: null};

    if (hash.startsWith('docs/')) {
        return {...none, doc: hash.slice('docs/'.length)};
    }

    if (hash === 'settings' || hash.startsWith('settings/')) {
        const [, tab, hook] = hash.split('/');

        return {...none, settings: {tab: settingsTab(tab), hook: hook || null}};
    }

    if (hash.startsWith('m/')) {
        const [id, tab] = hash.slice(2).split('/');

        return {...none, message: id || null, tab: tab || null};
    }

    return {...none, tab: /^[a-z]+$/.test(hash) ? hash : null};
}
const SEGMENT_LIMITS = {'GSM-7': {single: 160, concatenated: 153}, 'UCS-2': {single: 70, concatenated: 67}};

const el = {
    messages: document.getElementById('messages'),
    empty: document.getElementById('empty'),
    detail: document.getElementById('detail'),
    search: document.getElementById('search'),
    settingsToggle: document.getElementById('settings-toggle'),
    settings: document.getElementById('settings'),
    armed: document.getElementById('armed'),
    clear: document.getElementById('clear'),
    markRead: document.getElementById('mark-read'),
    notify: document.getElementById('notify'),
    themeToggle: document.getElementById('theme-toggle'),
    navAll: document.getElementById('nav-all'),
    navTree: document.getElementById('nav-tree'),
    navDocs: document.getElementById('nav-docs'),
    docsToggle: document.getElementById('docs-toggle'),
    docs: document.getElementById('docs'),
    reference: document.getElementById('reference'),
    workspace: document.querySelector('.workspace'),
    statMessages: document.getElementById('stat-messages'),
    statSegments: document.getElementById('stat-segments'),
    statRecipients: document.getElementById('stat-recipients'),
    brand: document.getElementById('brand'),
    connection: document.getElementById('connection'),
    import: document.getElementById('import'),
    importInput: document.getElementById('import-input'),
    dropzone: document.getElementById('dropzone'),
    dropzoneNote: document.getElementById('dropzone-note'),
    version: document.getElementById('version'),
};

/**
 * Where the url pointed when the page loaded. Read once: from here on the app writes the url, so
 * reading it again would only return what we just put there.
 */
const opened = readHash();

const state = {
    messages: [],
    selectedId: null,
    // Any tab name is accepted here; renderDetail falls back when the message has no such tab,
    // so this list cannot fall behind the tabs themselves.
    tab: opened.tab ?? 'message',
    filter: opened.folder ?? {channel: '', group: ''},
    availableChannels: [],
    search: '',
    // Ids the server matched on everything it stored, headers and full bodies included. Null while
    // that answer is out, so the list falls back to what the client can match by itself.
    searchIds: null,
    signature: '',
    providersSignature: '',
    // A url that names a message counts as a choice, so refresh() will not auto-open the newest.
    touched: opened.message !== null || opened.doc !== null || opened.settings !== null,
    // The settings page while it is open: its tab, the selected hook, and a new hook not yet saved.
    settings: null,
    hooks: [],
    config: null,
    version: '',
    forwardNotes: {},
    doc: null,
    mailBody: 'html',
    rawView: 'structured',
    sourceView: 'formatted',
    sourcePane: 'message',
    linkResults: {},
    // Reports with the DNS checks filled in, per message. Run when the tab is opened rather than
    // when the message is, so reading your post never waits on a resolver.
    authResults: {},
    authFailed: {},
    checkingLinks: false,
    endpoints: {providers: [], smtp: null, hook: null},
    scenarios: [],
    unread: 0,
    dlrProviders: [],
    // Push apps with their names and icons; null until asked, so the first push detail asks.
    pushApps: null,
};

const api = async (path, options = {}) => {
    const response = await fetch(`/api${path}`, {headers: {'Content-Type': 'application/json'}, ...options});

    if (!response.ok) {
        // The API says what was wrong in an error field, and that is worth more than a status code.
        const {error} = await response.json().catch(() => ({}));

        throw new Error(error ?? `${options.method ?? 'GET'} /api${path} failed: ${response.status}`);
    }

    return response.status === 204 ? null : response.json();
};

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => (
    {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char]
));

// Text context only, so quotes survive for the JSON highlighter to key on.
const escapeText = (value) => String(value ?? '').replace(/[&<>]/g, (char) => (
    {'&': '&amp;', '<': '&lt;', '>': '&gt;'}[char]
));

const formatTime = (iso) => new Date(iso).toLocaleTimeString([], {hour: '2-digit', minute: '2-digit', second: '2-digit'});

const formatDateTime = (iso) => new Date(iso).toLocaleString([], {
    day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', second: '2-digit',
});

const plural = (count, noun) => `${count} ${noun}${count === 1 ? '' : 's'}`;

/** Mirrors Core\Segments: one character outside GSM-7 pushes the whole message to UCS-2. */
const highlightBody = (body, ucs2Offsets = []) => {
    const offsets = new Set(ucs2Offsets);

    return [...body]
        .map((char, index) => (offsets.has(index)
            ? `<mark class="ucs2" title="Forces UCS-2 encoding">${escapeHtml(char)}</mark>`
            : escapeHtml(char)))
        .join('');
};

/** One bar per segment, each filled to how much of its capacity is used. */
const renderMeter = (message) => {
    const limits = SEGMENT_LIMITS[message.encoding];

    if (!limits || !message.segments) {
        return '';
    }

    const capacity = message.segments === 1 ? limits.single : limits.concatenated;
    const total = message.segments * capacity;
    const ucs2 = message.encoding === 'UCS-2';

    const parts = Array.from({length: message.segments}, (unused, index) => {
        const used = Math.max(0, Math.min(capacity, message.units - index * capacity));

        return `<span class="meter-part${ucs2 ? ' ucs2' : ''}">
            <span class="meter-fill" style="width: ${(used / capacity) * 100}%"></span>
        </span>`;
    }).join('');

    return `
        <div class="meter">${parts}</div>
        <p class="meter-caption">
            ${escapeHtml(message.encoding)} &middot; ${plural(message.segments, 'segment')} &middot;
            ${message.units} of ${total} ${ucs2 ? 'code units' : 'septets'} used &middot;
            ${plural(message.characters, 'character')}
        </p>
    `;
};

/** Colours an already escaped JSON string; keys and values get their own token class. */
const highlightJson = (json) => json.replace(
    /("(\\u[a-zA-Z0-9]{4}|\\[^u]|[^\\"])*"(\s*:)?|\b(true|false|null)\b|-?\d+(?:\.\d*)?(?:[eE][+-]?\d+)?)/g,
    (match) => {
        if (/^"/.test(match)) {
            return `<span class="tok-${/:$/.test(match) ? 'key' : 'string'}">${match}</span>`;
        }

        return `<span class="tok-${/true|false|null/.test(match) ? 'literal' : 'number'}">${match}</span>`;
    },
);

/** Splits the stored request into headers and body, pretty-printing the body when it is JSON. */
const renderRaw = (rawRequest) => {
    const separator = rawRequest.indexOf('\n\n');
    const head = separator === -1 ? rawRequest : rawRequest.slice(0, separator);
    const body = separator === -1 ? '' : rawRequest.slice(separator + 2);

    if (body.trim() === '') {
        return `<pre>${escapeHtml(head)}</pre>`;
    }

    try {
        const formatted = JSON.stringify(JSON.parse(body), null, 2);

        return `<pre>${escapeHtml(head)}\n\n<span class="json">${highlightJson(escapeText(formatted))}</span></pre>`;
    } catch {
        // Not JSON (form encoded, XML, whatever the provider takes): show it untouched.
        return `<pre>${escapeHtml(rawRequest)}</pre>`;
    }
};

/** Pretty-prints a standalone JSON string, leaving anything else alone. */
const formatJson = (value) => {
    try {
        return highlightJson(escapeText(JSON.stringify(JSON.parse(value), null, 2)));
    } catch {
        return escapeHtml(value);
    }
};

const visibleMessages = () => state.messages.filter((message) => {
    if (!matchesFilter(message, state.filter)) {
        return false;
    }

    const needle = state.search.toLowerCase();

    return needle === ''
        || message.to.toLowerCase().includes(needle)
        || message.body.toLowerCase().includes(needle)
        || (state.searchIds?.has(message.id) ?? false);
});

const isNarrowed = () => state.filter.channel !== '' || state.search !== '';

/** Inside a folder or a search the button only reaches what is shown, and says so. */
const renderClear = () => {
    const count = visibleMessages().length;

    el.clear.textContent = isNarrowed() ? `Delete ${count}` : 'Delete all';
    el.clear.title = isNarrowed() ? `Delete the ${plural(count, 'message')} shown, nothing else` : 'Delete every message';
    el.clear.disabled = count === 0;

    // The same goes for marking read: a folder with nothing unread has nothing to offer.
    const unread = isNarrowed() ? visibleMessages().filter((message) => !message.read).length : state.unread;

    el.markRead.hidden = unread === 0;
    el.markRead.textContent = isNarrowed() ? `Mark ${unread} read` : 'Mark all read';
    el.markRead.title = isNarrowed() ? `Mark the ${plural(unread, 'unread message')} shown as read` : 'Mark every message as read';
};

const renderSidebar = () => {
    const count = (tally) => `
        <span class="count">
            ${tally.unread > 0 ? `<span class="unread-count">${tally.unread}</span>` : ''}
            ${tally.total}
        </span>
    `;

    el.navAll.innerHTML = `
        <li>
            <button type="button" data-filter-channel="" data-filter-group=""
                    aria-current="${!state.filter.channel && !state.filter.group}">
                <span>All messages</span>
                ${count({total: state.messages.length, unread: state.unread})}
            </button>
        </li>
    `;

    const collapsed = collapsedChannels();
    const extraGroups = {webhook: state.hooks.map((hook) => hook.name)};
    const tree = buildTree(state.messages, {available: state.availableChannels, extraGroups});

    const appOf = (id) => appFor({from: id, meta: {app: id}}, state.pushApps ?? []);
    const pushNames = (tree.find((channel) => channel.id === 'push')?.groups ?? []).map((item) => appOf(item.name).name);

    // A push app is known by its bundle id or project; the name and icon are what a person recognises.
    // Two apps can derive the same name (a prod and a test project), and then only the id tells them apart.
    const groupLabel = (channel, name) => {
        if (channel !== 'push') {
            return `<span class="nav-label">${escapeHtml(name)}</span>`;
        }

        const app = appOf(name);
        const label = pushNames.filter((other) => other === app.name).length > 1 ? app.id : app.name;
        const icon = app.icon
            ? `<img class="nav-app-icon" src="${escapeHtml(app.icon)}" alt="">`
            : `<span class="nav-app-icon" style="background: ${appColour(app.id)}">${escapeHtml(appInitial(app.name))}</span>`;

        return `${icon}<span class="nav-label" title="${escapeHtml(app.id)}">${escapeHtml(label)}</span>`;
    };

    const group = (channel, item) => {
        const tag = channel.id !== 'webhook' && item.providers.length === 1
            ? `<span class="nav-provider">${escapeHtml(item.providers[0])}</span>`
            : '';
        const settings = channel.id === 'webhook' ? `
            <button type="button" class="nav-settings" data-hook-settings="${escapeHtml(item.name)}"
                    title="Settings for ${escapeHtml(item.name)}">
                <svg viewBox="0 0 16 16" aria-hidden="true">
                    <path d="M2.5 4.5h11M2.5 11.5h11"/>
                    <circle cx="6" cy="4.5" r="1.8"/>
                    <circle cx="10.5" cy="11.5" r="1.8"/>
                </svg>
                <span class="sr-only">Settings for ${escapeHtml(item.name)}</span>
            </button>
        ` : '';

        return `
            <li class="nav-group">
                <button type="button" data-filter-channel="${channel.id}" data-filter-group="${escapeHtml(item.name)}"
                        aria-current="${state.filter.channel === channel.id && state.filter.group === item.name}">
                    <span class="nav-name">${groupLabel(channel.id, item.name)}${tag}</span>
                    ${count(item)}
                </button>
                ${settings}
            </li>
        `;
    };

    el.navTree.innerHTML = tree.map((channel) => {
        const open = !collapsed.has(channel.id);

        return `
            <li class="nav-channel">
                <div class="nav-folder">
                    <button type="button" class="nav-caret" data-toggle-channel="${channel.id}"
                            aria-expanded="${open}" ${channel.groups.length === 0 ? 'disabled' : ''}
                            title="${open ? 'Collapse' : 'Expand'} ${escapeHtml(channel.label)}">
                        <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M6 4l4 4-4 4"/></svg>
                    </button>
                    <button type="button" data-filter-channel="${channel.id}" data-filter-group=""
                            aria-current="${state.filter.channel === channel.id && !state.filter.group}"
                            ${!open && state.filter.channel === channel.id && state.filter.group ? 'data-holds-current' : ''}>
                        <span>${escapeHtml(channel.label)}</span>
                        ${count(channel)}
                    </button>
                </div>
                ${open && channel.groups.length > 0
                    ? `<ul class="nav nav-groups">${channel.groups.map((item) => group(channel, item)).join('')}</ul>`
                    : ''}
            </li>
        `;
    }).join('') || '<li><button type="button" disabled><span>Nothing yet</span></button></li>';
};

/** The unread count belongs in the title too: the tab is often the only thing you can see. */
const renderTitle = () => {
    document.title = state.unread > 0 ? `(${state.unread}) msgpit` : 'msgpit';
};

const renderStats = () => {
    const messages = visibleMessages();
    const segments = messages.reduce((total, message) => total + (message.segments ?? 0), 0);
    const recipients = new Set(messages.map((message) => message.to)).size;

    renderTitle();
    renderClear();
    el.statMessages.textContent = plural(messages.length, 'message');
    el.statSegments.textContent = plural(segments, 'segment');
    el.statRecipients.textContent = plural(recipients, 'recipient');
};

/**
 * What to point an application at, taken from the running instance rather than written down here:
 * every enabled provider with its own base url, smtp when it is listening, and the webhook
 * receiver, where any name after the base url is a hook of its own.
 */
const renderEmptyState = () => {
    const rows = state.endpoints.providers
        .flatMap((provider) => [
            [provider.id, provider.baseUrl],
            ...(provider.tokenUrl ? [[`${provider.id} token`, provider.tokenUrl]] : []),
        ])
        .concat(state.endpoints.smtp
            ? [['email', `smtp://${state.endpoints.smtp.host}:${state.endpoints.smtp.port}`]]
            : [])
        .concat(state.endpoints.hook ? [['webhook', `${state.endpoints.hook.baseUrl}<name>`]] : []);

    el.empty.innerHTML = rows.length === 0
        ? 'Nothing captured yet.'
        : `
            <span class="empty-title">Nothing captured yet.</span>
            <span>Point your application at one of these and send something.</span>
            <span class="endpoints">
                ${rows.map(([label, url]) => `
                    <span class="endpoint">
                        <span class="tag">${escapeHtml(label)}</span>
                        <code>${escapeHtml(url)}</code>
                    </span>
                `).join('')}
            </span>
            <span class="empty-or">or drop a .eml file anywhere on this page</span>
        `;
};

/**
 * Who a message went to, short enough to leave room for what it says. An import holds every
 * address in one field, and spelling all three out fills the line before the body starts.
 */
const recipientLabel = (message) => {
    const first = String(message.to ?? '').split(',')[0].trim();
    const more = (message.meta.recipients ?? 1) - 1;

    return more > 0 ? `${first} +${more}` : first;
};

/** What msgpit answered the sender, as a tag: the status is the thing a hook test is usually about. */
const responseTag = (message) => {
    const response = message.meta.response;

    if (!response) {
        return '';
    }

    return `<span class="tag${response.status >= 400 ? ' status-failed' : ''}">
        answered ${response.status}${response.overridden ? ' via url' : ''}
    </span>`;
};

const renderWebhookItem = (message) => `
    <li data-id="${escapeHtml(message.id)}" aria-selected="${message.id === state.selectedId}"
        class="${message.read ? '' : 'unread'}">
        <div class="list-head">
            <span class="to request-summary">
                <span class="method">${escapeHtml(message.meta.method)}</span>
                <span class="request-path">${escapeHtml(message.meta.path ?? '/')}</span>
            </span>
            <time datetime="${escapeHtml(message.createdAt)}">${formatTime(message.createdAt)}</time>
        </div>
        <p class="recipient">${escapeHtml(message.to)} &middot; from ${escapeHtml(message.from ?? 'unknown')}</p>
        <p class="preview">${escapeHtml(message.body) || '<em>empty</em>'}</p>
        <div class="tags">
            <span class="tag">${escapeHtml(message.channel)}</span>
            ${responseTag(message)}
            <span class="tag status-${escapeHtml(message.status)}">${escapeHtml(message.status)}</span>
        </div>
    </li>
`;

const renderPushItem = (message) => {
    const headline = pushHeadline(message);
    const app = appFor(message, state.pushApps ?? []);

    return `
        <li data-id="${escapeHtml(message.id)}" aria-selected="${message.id === state.selectedId}"
            class="${message.read ? '' : 'unread'}">
            <div class="list-head">
                <span class="to${headline === null ? ' muted' : ''}">${escapeHtml(headline ?? '(data only)')}</span>
                <time datetime="${escapeHtml(message.createdAt)}">${formatTime(message.createdAt)}</time>
            </div>
            <p class="recipient">${escapeHtml(app.name)} &middot; ${escapeHtml(describeTarget(message.to).short)}</p>
            ${message.body ? `<p class="preview">${escapeHtml(message.body)}</p>` : ''}
            <div class="tags">
                <span class="tag">${escapeHtml(message.provider)}</span>
                <span class="tag">${escapeHtml(message.channel)}</span>
                <span class="tag status-${escapeHtml(message.status)}">${escapeHtml(message.status)}</span>
            </div>
        </li>
    `;
};

const renderList = () => {
    const messages = visibleMessages();

    el.empty.hidden = messages.length > 0;

    // The endpoint list is for an inbox that never received anything, not for a folder that is empty.
    if (messages.length === 0 && state.messages.length > 0) {
        el.empty.innerHTML = `<span class="empty-title">${state.search === '' ? 'No messages in this folder.' : 'Nothing matches.'}</span>`;
    } else if (messages.length === 0) {
        renderEmptyState();
    }

    el.messages.innerHTML = messages.map((message) => (isWebhook(message) ? renderWebhookItem(message) : isPush(message) ? renderPushItem(message) : `
        <li data-id="${escapeHtml(message.id)}" aria-selected="${message.id === state.selectedId}"
            class="${message.read ? '' : 'unread'}">
            <div class="list-head">
                <span class="to">${escapeHtml(message.channel === 'email' ? (message.meta.subject || '(no subject)') : message.to)}</span>
                <time datetime="${escapeHtml(message.createdAt)}">${formatTime(message.createdAt)}</time>
            </div>
            ${message.channel === 'email' ? `<p class="recipient">${escapeHtml(recipientLabel(message))}</p>` : ''}
            <p class="preview">${escapeHtml(message.body) || '<em>empty</em>'}</p>
            <div class="tags">
                <span class="tag${message.meta.imported ? ' imported' : ''}">${message.meta.imported ? 'imported' : escapeHtml(message.provider)}</span>
                <span class="tag">${escapeHtml(message.channel)}</span>
                ${message.segments ? `<span class="tag${message.encoding === 'UCS-2' ? ' encoding-ucs2' : ''}">${escapeHtml(message.encoding)} &middot; ${message.segments}</span>` : ''}
                <span class="tag status-${escapeHtml(message.status)}">${escapeHtml(message.status)}</span>
            </div>
        </li>
    `)).join('');
};

const formatBytes = (bytes) => (bytes < 1024
    ? `${bytes} B`
    : (bytes < 1024 * 1024 ? `${Math.round(bytes / 1024)} kB` : `${(bytes / (1024 * 1024)).toFixed(1)} MB`));

const partUrl = (message, part) => `/api/messages/${message.id}/parts/${part.id}`;

/**
 * The html as the recipient would see it, rendered in a sandboxed iframe: no scripts, no forms,
 * and its own origin, so a captured mail cannot touch msgpit. Images the mail carries are
 * referenced by cid, which means nothing to a browser, so those become part URLs first.
 */
const renderMailPreview = (message) => {
    const inline = (message.parts ?? []).filter((part) => part.contentId);

    const html = inline.reduce(
        (carry, part) => carry.replaceAll(`cid:${part.contentId}`, `${location.origin}${partUrl(message, part)}`),
        message.html,
    );

    // A browser with no stylesheet falls back to Times, which no mail client does: they all apply
    // a default of their own. Set one here too, as a starting point the message overrides the
    // moment it says anything about type itself.
    const base = `<style>
        html { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
               font-size: 14px; line-height: 1.5; color: #1a1a1a; background: #fff; }
    </style>`;

    return `<iframe class="mail-preview" sandbox="allow-popups" referrerpolicy="no-referrer"
                    title="Message preview" srcdoc="${escapeHtml(base + html)}"></iframe>`;
};

const mailHeaders = (message) => {
    const meta = message.meta;

    const rows = [
        ['From', message.from],
        ['To', meta.to ?? message.to],
        ['Cc', meta.cc],
        ['Reply-To', meta.replyTo],
        // Nothing was delivered for an import, so the row says where the addresses came from.
        [meta.imported ? 'Recipients' : 'Delivered to', meta.to === message.to ? null : message.to],
        ['Captured', formatDateTime(message.createdAt)],
    ].filter(([, value]) => value);

    return `<dl class="fields">${rows.map(([label, value]) => `
        <dt>${escapeHtml(label)}</dt><dd>${escapeHtml(value)}</dd>
    `).join('')}</dl>`;
};

/**
 * Which body to show. A mail usually carries both, and the plain text alternative is the one
 * people forget to keep in step, so switching has to be one click rather than a different tab.
 */
const bodyToggle = (message) => {
    if (message.html === null || message.text === null) {
        return '';
    }

    const option = (value, label) => `
        <button type="button" data-body="${value}" aria-pressed="${state.mailBody === value}">${label}</button>
    `;

    return `<div class="switch" role="group" aria-label="Message format">
        ${option('html', 'HTML')}${option('text', 'Plain text')}
    </div>`;
};

const SECTIONS = {
    spam: 'Spam filters',
    authentication: 'Authentication',
    reputation: 'Reputation',
    content: 'Message content',
    headers: 'Headers',
    links: 'Links',
};

const STATUS_LABEL = {pass: 'ok', warn: 'could be better', fail: 'problem', skip: 'not applicable'};

/**
 * One finding. The evidence is what makes it usable: "no List-Unsubscribe" is an opinion, the
 * header that was actually read is a fact, and only the second one says where to look.
 */
const renderFinding = (finding) => `
    <li class="finding-row status-${escapeHtml(finding.status)}">
        <div class="finding-head">
            <span class="finding-mark" title="${escapeHtml(STATUS_LABEL[finding.status] ?? finding.status)}"></span>
            <span class="finding-title">${escapeHtml(finding.title)}</span>
            ${finding.penalty > 0 ? `<span class="finding-penalty">&minus;${finding.penalty.toFixed(1)}</span>` : ''}
        </div>
        ${finding.explanation ? `<p class="finding-why">${escapeHtml(finding.explanation)}</p>` : ''}
        ${finding.evidence.length > 0
            ? `<details class="finding-evidence">
                   <summary>${finding.evidence.length} ${finding.evidence.length === 1 ? 'detail' : 'details'}</summary>
                   <pre>${finding.evidence.map(escapeHtml).join('\n')}</pre>
               </details>`
            : ''}
    </li>
`;

const mailPanels = {
    /**
     * What a receiving server is likely to hold against this message, drawn together from the
     * other tabs. Not a prediction: real filters weigh reputation and sending history that
     * nothing here can see.
     */
    report: (message) => {
        const report = state.authResults[message.id] ?? message.report;
        const tone = verdict(report.score >= 8, report.score >= 6);
        const sections = Object.entries(SECTIONS)
            .map(([id, title]) => [title, report.findings.filter((finding) => finding.section === id)])
            .filter(([, findings]) => findings.length > 0);

        return `
            <div class="score-head">
                <div class="score score-${tone}">
                    <strong>${report.score.toFixed(1)}</strong>
                    <span>of ${report.max}</span>
                </div>
                <p>
                    ${report.passed} of ${report.applicable} checks passed.
                    ${report.skipped > 0
                        ? `${report.skipped} ${report.skipped === 1 ? 'check does' : 'checks do'} not apply to this message and are left out of the score.`
                        : ''}
                    <br>
                    <span class="score-caveat">Computed from the message alone. A real filter also weighs reputation and history.</span>
                </p>
            </div>
            ${sections.map(([title, findings]) => `
                <h3>${escapeHtml(title)}</h3>
                ${title === SECTIONS.authentication && !state.authResults[message.id] ? `
                    <p class="check-prompt">
                        ${state.authFailed[message.id]
                            ? 'Those lookups did not come back. <button type="button" class="ghost" data-authentication>Try again</button>'
                            : 'Asking DNS what the sender\'s own zone says. Nothing leaves the network beyond those lookups.'}
                    </p>
                ` : ''}
                <ul class="findings">${findings.map(renderFinding).join('')}</ul>
            `).join('')}
        `;
    },

    message: (message) => {
        const showHtml = message.html !== null && (state.mailBody === 'html' || message.text === null);

        return `
            <h3>Headers</h3>
            ${mailHeaders(message)}
            <div class="body-head">
                ${bodyToggle(message)}
                <h3>${showHtml ? 'As the recipient sees it' : 'Plain text'}</h3>
            </div>
            ${showHtml
                ? renderMailPreview(message)
                : `<p class="body-text">${escapeHtml(message.text ?? message.body) || '<em>empty</em>'}</p>`}
        `;
    },

    /**
     * Every header, not the handful the summary shows. This is where mail analysis actually
     * happens: a missing Date, a Return-Path that disagrees with From, a List-Unsubscribe that
     * never made it in.
     */
    headers: (message) => {
        const headers = message.headers ?? {};
        const names = Object.keys(headers);

        if (names.length === 0) {
            return '<p class="empty">No headers were recorded.</p>';
        }

        // The ones people look for first, in the order they expect them.
        const order = ['from', 'to', 'cc', 'bcc', 'reply-to', 'return-path', 'subject', 'date', 'message-id'];
        const sorted = [
            ...order.filter((name) => name in headers),
            ...names.filter((name) => !order.includes(name)).sort(),
        ];

        return `
            <h3>${plural(names.length, 'header')}</h3>
            <div class="table-scroll">
                <table class="headers">
                    <tbody>
                        ${sorted.map((name) => `
                            <tr>
                                <td class="header-name">${escapeHtml(name)}</td>
                                <td class="header-value">${escapeHtml(headers[name])}</td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
            </div>
        `;
    },

    links: (message) => {
        const results = state.linkResults[message.id];

        if (!results) {
            return `
                <h3>${plural(message.links.length, 'link')} in this message</h3>
                <ul class="findings">
                    ${message.links.map((link) => `
                        <li>
                            <div class="finding">
                                <span class="tag">${escapeHtml(link.kind)}</span>
                                <span class="link-url">${escapeHtml(link.url)}</span>
                            </div>
                        </li>
                    `).join('')}
                </ul>
                <div class="notice">
                    <p><strong>Checking these fetches them for real.</strong> It is the only thing
                    msgpit does that leaves your machine. Links in mail often carry a one-shot
                    token, so fetching a password reset or an unsubscribe link can spend it, and a
                    tracking pixel will count the fetch as somebody reading the message.</p>
                    <button type="button" class="primary" id="check-links" ${state.checkingLinks ? 'disabled' : ''}>
                        ${state.checkingLinks ? 'Checking...' : 'Check these links'}
                    </button>
                </div>
            `;
        }

        const row = (link) => {
            const failed = link.status === null || link.status >= 400;
            const redirected = link.status !== null && link.status >= 300 && link.status < 400;

            return `
                <li>
                    <div class="finding">
                        <span class="tag ${failed ? 'status-failed' : (redirected ? '' : 'status-delivered')}">
                            ${link.status ?? 'failed'}
                        </span>
                        <span class="tag">${escapeHtml(link.kind)}</span>
                        <span class="link-url">${escapeHtml(link.url)}</span>
                    </div>
                    ${link.redirect ? `<p class="link-note">redirects to ${escapeHtml(link.redirect)}</p>` : ''}
                    ${link.reason ? `<p class="link-note">${escapeHtml(link.reason)}</p>` : ''}
                </li>
            `;
        };

        const broken = results.filter((link) => link.status === null || link.status >= 400);

        return `
            <h3>${broken.length === 0 ? 'Every link answered' : `${plural(broken.length, 'link')} did not answer`}</h3>
            <ul class="findings links">${results.map(row).join('')}</ul>
            <p class="muted source">
                <button type="button" class="ghost" id="check-links">Check again</button>
            </p>
        `;
    },

    /** A ring showing how the three verdicts divide the tested clients. */
    html: (message) => {
        const check = message.htmlCheck;
        const circumference = 2 * Math.PI * 54;
        let offset = 0;

        // A hair of track between the segments: three arcs meeting edge to edge read as one shape
        // however far apart their colours are.
        const gap = circumference * 0.006;

        const arc = (share, className) => {
            const length = share / 100 * circumference;
            const drawn = Math.max(0, length - gap);
            const segment = `<circle class="${className}" cx="64" cy="64" r="54" fill="none" stroke-width="16"
                stroke-dasharray="${drawn} ${circumference - drawn}" stroke-dashoffset="${-offset}"></circle>`;
            offset += length;

            return segment;
        };

        const bar = (finding) => {
            const share = (value) => (finding.tested === 0 ? 0 : value / finding.tested * 100);

            return `
                <li>
                    <div class="finding">
                        <span class="finding-title">${escapeHtml(finding.title)}</span>
                        <span class="tag">${escapeHtml(finding.category)}</span>
                        ${finding.occurrences > 1 ? `<span class="finding-count">&times;${finding.occurrences}</span>` : ''}
                    </div>
                    <div class="support" title="${finding.supported} yes, ${finding.partial} partial, ${finding.unsupported} no">
                        <span class="yes" style="width:${share(finding.supported)}%"></span>
                        <span class="partly" style="width:${share(finding.partial)}%"></span>
                        <span class="no" style="width:${share(finding.unsupported)}%"></span>
                    </div>
                </li>
            `;
        };

        return `
            <div class="html-check">
                <svg class="ring" viewBox="0 0 128 128" aria-hidden="true">
                    <circle cx="64" cy="64" r="54" fill="none" stroke-width="16" class="track"></circle>
                    ${arc(check.supported, 'yes')}${arc(check.partial, 'partly')}${arc(check.unsupported, 'no')}
                    <text x="64" y="60" text-anchor="middle" class="ring-value">${check.supported.toFixed(1)}%</text>
                    <text x="64" y="78" text-anchor="middle" class="ring-label">support</text>
                </svg>
                <ul class="legend">
                    <li><span class="swatch yes"></span>${check.supported.toFixed(2)}% supported</li>
                    <li><span class="swatch partly"></span>${check.partial.toFixed(2)}% partially</li>
                    <li><span class="swatch no"></span>${check.unsupported.toFixed(2)}% not supported</li>
                    <li class="muted">${check.tested} results across ${plural(check.features, 'feature')}</li>
                </ul>
            </div>

            ${check.warnings.length === 0
                ? '<p class="empty">Everything this message uses is widely supported.</p>'
                : `<h3>${plural(check.warnings.length, 'feature')} worth checking</h3>
                   <ul class="findings">${check.warnings.map(bar).join('')}</ul>`}

            <p class="muted source">
                Based on compatibility data from
                <a href="https://www.caniemail.com" target="_blank" rel="noreferrer noopener">caniemail.com</a>${check.dataUpdated ? `, updated ${escapeHtml(check.dataUpdated.slice(0, 10))}` : ''}.
            </p>
        `;
    },

    spam: (message) => {
        const spam = message.meta.spam;
        const share = Math.max(0, Math.min(1, spam.score / Math.max(spam.threshold, 0.1)));

        const rows = spam.rules.map((rule) => `
            <tr class="${rule.points > 0 ? 'costly' : ''}">
                <td class="points">${rule.points > 0 ? '+' : ''}${rule.points.toFixed(1)}</td>
                <td class="rule">${escapeHtml(rule.name)}</td>
                <td>${escapeHtml(rule.description)}</td>
            </tr>
        `).join('');

        return `
            <h3>Score</h3>
            <p class="spam-score ${spam.spam ? 'is-spam' : ''}">
                <strong>${spam.score.toFixed(1)}</strong>
                <span>of ${spam.threshold.toFixed(1)}</span>
                <span class="tag ${spam.spam ? 'status-failed' : 'status-delivered'}">
                    ${spam.spam ? 'would be marked as spam' : 'would pass'}
                </span>
            </p>
            <div class="meter">
                <span class="meter-part${spam.spam ? ' ucs2' : ''}">
                    <span class="meter-fill" style="width: ${share * 100}%"></span>
                </span>
            </div>
            ${spam.rules.length === 0
                ? '<p class="empty">No rules fired.</p>'
                : `<h3>What it reacted to</h3>
                   <div class="table-scroll"><table class="rules"><tbody>${rows}</tbody></table></div>`}
        `;
    },

    attachments: (message) => {
        const attachments = (message.parts ?? []).filter((part) => part.disposition === 'attachment');

        return `
            <h3>${plural(attachments.length, 'attachment')}</h3>
            <ul class="attachments">
                ${attachments.map((part) => `
                    <li>
                        <a href="${partUrl(message, part)}?download=1" download>
                            <span class="attachment-name">${escapeHtml(part.filename ?? 'unnamed')}</span>
                            <span class="attachment-meta">${escapeHtml(part.contentType)} &middot; ${formatBytes(part.size)}</span>
                        </a>
                    </li>
                `).join('')}
            </ul>
        `;
    },
};

const panels = {
    message: (message) => `
        <h3>Body</h3>
        <p class="body-text">${highlightBody(message.body, message.ucs2Offsets) || '<em>empty</em>'}</p>
        ${message.segments ? `<h3>Segments</h3>${renderMeter(message)}` : ''}
        <h3>Routing</h3>
        <dl class="fields">
            <dt>From</dt><dd>${escapeHtml(message.from ?? '-')}</dd>
            <dt>To</dt><dd>${escapeHtml(message.to)}</dd>
            <dt>Provider reference</dt><dd>${escapeHtml(message.providerRef ?? '-')}</dd>
            <dt>Batch</dt><dd>${escapeHtml(message.batchId)}</dd>
            <dt>Captured</dt><dd>${formatDateTime(message.createdAt)}</dd>
        </dl>
    `,

    /**
     * What the message is made of: the message as it arrived, and the html as the sender wrote it,
     * which is not always what the preview suggests. One tab with two views rather than two tabs,
     * because it is one question asked twice: what is actually in here.
     */
    raw: (message) => {
        if (!isMail(message)) {
            return `<h3>Request as received</h3>${renderRaw(message.rawRequest ?? '')}`;
        }

        const html = message.html !== null;
        const showHtml = html && state.sourcePane === 'html';

        return `
            <div class="body-head">
                ${html ? `<div class="switch" role="group" aria-label="Source">
                    <button type="button" data-pane="message" aria-pressed="${!showHtml}">Message</button>
                    <button type="button" data-pane="html" aria-pressed="${showHtml}">HTML</button>
                </div>` : ''}
                ${showHtml
                    ? `<div class="switch subtle" role="group" aria-label="HTML layout">
                           <button type="button" data-source="formatted" aria-pressed="${state.sourceView !== 'original'}">Formatted</button>
                           <button type="button" data-source="original" aria-pressed="${state.sourceView === 'original'}">Original</button>
                       </div>`
                    : `<div class="switch subtle" role="group" aria-label="Message layout">
                           <button type="button" data-raw="structured" aria-pressed="${state.rawView !== 'plain'}">Structured</button>
                           <button type="button" data-raw="plain" aria-pressed="${state.rawView === 'plain'}">Plain</button>
                       </div>`}
                <h3>${showHtml ? 'HTML source' : 'Message as received'}</h3>
            </div>
            ${showHtml
                ? `<pre class="source-html code">${renderHtmlSource(message.html ?? '', {format: state.sourceView !== 'original'})}</pre>`
                : (state.rawView !== 'plain'
                    ? renderRawMessage(message.rawRequest ?? '')
                    : renderRaw(message.rawRequest ?? ''))}
        `;
    },

    delivery: (message) => `
        <h3>Report back to the app</h3>
        <div class="dlr-actions">
            <button type="button" class="primary" data-dlr="delivered">Mark delivered</button>
            <button type="button" class="ghost danger" data-dlr="failed">Mark failed</button>
        </div>
        ${message.deliveryReports.length === 0
            ? '<p class="empty">No delivery reports sent yet. Set MSGPIT_SPRYNG_DLR_URL to have msgpit call your app back.</p>'
            : message.deliveryReports.map((report) => `
                <div class="report">
                    <div class="report-head">
                        <span class="tag status-${escapeHtml(report.status)}">${escapeHtml(report.status)}</span>
                        <span class="url" title="${escapeHtml(report.url)}">${escapeHtml(report.url)}</span>
                        <span>${report.responseStatus ?? 'no response'} &middot; ${formatTime(report.sentAt)}</span>
                    </div>
                    <pre>${formatJson(report.responseBody ?? '')}</pre>
                </div>
            `).join('')}
    `,

    meta: (message) => `
        <h3>Provider extras</h3>
        ${Object.keys(message.meta).length === 0
            ? '<p class="empty">This request carried no extra fields.</p>'
            : `<pre>${escapeHtml(JSON.stringify(message.meta, null, 2))}</pre>`}
    `,
};


/** The request line with the hook path, which the meta leaves out. msgpit-* parameters are not stored. */
const requestTarget = (message) => {
    const [, target] = (message.rawRequest ?? '').split('\n')[0].split(' ');

    return target ?? `${message.meta.path ?? '/'}${message.meta.query ? `?${message.meta.query}` : ''}`;
};

const maskedNote = (message, action) => {
    const masked = message.webhook.maskedHeaders;

    return masked.length === 0
        ? ''
        : `<p class="form-hint masked-note">${escapeHtml(masked.join(', '))} ${masked.length === 1 ? 'was' : 'were'} stored masked,
           so ${action}.</p>`;
};

const nameValueTable = (rows) => `
    <div class="table-scroll">
        <table class="headers">
            <tbody>
                ${rows.map(([name, value]) => `
                    <tr>
                        <td class="header-name">${escapeHtml(name)}</td>
                        <td class="header-value">${value}</td>
                    </tr>
                `).join('')}
            </tbody>
        </table>
    </div>
`;

/** Form fields, with uploaded files matched to their stored parts in the order they came. */
const formRows = (message) => {
    const files = (message.parts ?? []).slice();

    return message.meta.form.map((field) => {
        if (field.filename === undefined) {
            return [field.name, escapeHtml(field.value)];
        }

        const part = files.shift();
        const filename = escapeHtml(field.filename || 'unnamed');
        const details = `<span class="attachment-meta">${escapeHtml(field.contentType)} &middot; ${formatBytes(field.size)}</span>`;

        return [field.name, `${part ? `<a href="${partUrl(message, part)}?download=1" download>${filename}</a>` : filename} ${details}`];
    });
};

/** A binary body is not in the detail: it would arrive mangled, so it is offered as a file. */
const binaryBodyNote = (message) => `
    <p class="muted">Binary body, ${formatBytes(message.meta.size ?? 0)}.
       <a href="/api/messages/${encodeURIComponent(message.id)}/body" download>Download it</a> to see it byte for byte.</p>
`;

const requestBody = (message) => {
    const hook = message.webhook;
    const multipart = String(message.meta.contentType ?? '').startsWith('multipart/');

    if (hook.binary) {
        return binaryBodyNote(message);
    }

    if ((hook.body ?? '') === '') {
        return '<p class="muted">No body.</p>';
    }

    // A multipart body is mostly boundaries; the fields above already say what is in it.
    if (multipart && message.meta.form) {
        return '<p class="muted">The multipart body as it was sent is under Raw.</p>';
    }

    return `<pre class="json">${formatJson(hook.body)}</pre>`;
};

const webhookPanels = {
    raw: (message) => `
        <h3>Request as received</h3>
        ${renderRaw(message.rawRequest ?? '')}
        ${message.webhook.binary ? binaryBodyNote(message) : ''}
    `,

    message: (message) => {
        const hook = message.webhook;
        const response = message.meta.response ?? {};
        const params = [...new URLSearchParams(message.meta.query ?? '')];
        const masked = new Set(hook.maskedHeaders);

        return `
            <div class="request-line">
                <span class="method">${escapeHtml(message.meta.method)}</span>
                <code class="request-target">${escapeHtml(requestTarget(message))}</code>
                <button type="button" class="ghost" data-copy-curl>Copy as curl</button>
            </div>
            ${maskedNote(message, 'the copied command leaves out what was masked: add the real value before running it')}
            <dl class="fields">
                <dt>Hook</dt><dd>${escapeHtml(message.to)}</dd>
                <dt>From</dt><dd>${escapeHtml(message.from ?? '-')}</dd>
                <dt>Content type</dt><dd>${escapeHtml(message.meta.contentType ?? '-')}</dd>
                <dt>Size</dt><dd>${formatBytes(message.meta.size ?? 0)}</dd>
                <dt>msgpit answered</dt><dd>${escapeHtml(response.status ?? '-')}${response.delay > 0 ? ` after ${response.delay} s` : ''}${response.overridden ? ', as the url asked' : ''}</dd>
                <dt>Captured</dt><dd>${formatDateTime(message.createdAt)}</dd>
            </dl>
            ${params.length > 0 ? `<h3>${plural(params.length, 'query parameter')}</h3>${nameValueTable(params.map(([name, value]) => [name, escapeHtml(value)]))}` : ''}
            <h3>${plural(Object.keys(hook.headers).length, 'header')}</h3>
            ${nameValueTable(Object.entries(hook.headers).map(([name, value]) => [
                name,
                `${escapeHtml(value)}${masked.has(name) ? ' <span class="tag masked">masked</span>' : ''}`,
            ]))}
            ${message.meta.form ? `<h3>${plural(message.meta.form.length, 'form field')}</h3>${nameValueTable(formRows(message))}` : ''}
            <h3>Body</h3>
            ${requestBody(message)}
        `;
    },

    forward: (message) => {
        const hook = message.webhook;
        const note = state.forwardNotes[message.id];

        return `
            <h3>Forward to</h3>
            ${hook.forwardUrl
                ? `<p class="forward-target"><code>${escapeHtml(hook.forwardUrl)}</code></p>
                   <div class="dlr-actions">
                       <button type="button" class="primary" data-forward>Send again</button>
                       <button type="button" class="ghost" data-hook-settings="${escapeHtml(message.to)}">Change in hook settings</button>
                   </div>
                   ${maskedNote(message, 'sending again leaves them out rather than sending the asterisks')}`
                : `<div class="notice">
                       <p>Requests to <code>${escapeHtml(message.to)}</code> stay here. Give the hook a
                       forward url in its settings, or set <code>${forwardVariable(message.to)}</code> in
                       msgpit's environment, and every request is passed on to your app as it arrives.</p>
                       <button type="button" class="primary" data-hook-settings="${escapeHtml(message.to)}">Hook settings</button>
                   </div>`}
            ${note?.error ? `<p class="form-error">${escapeHtml(note.error)}</p>` : ''}
            ${note?.omitted?.length > 0 ? `<p class="form-hint">Sent again without ${escapeHtml(note.omitted.join(', '))}.</p>` : ''}
            <h3>${message.deliveryReports.length === 0 ? 'Not forwarded yet' : plural(message.deliveryReports.length, 'attempt')}</h3>
            ${message.deliveryReports.map((report) => `
                <div class="report">
                    <div class="report-head">
                        <span class="tag status-${escapeHtml(report.status)}">${escapeHtml(report.status)}</span>
                        <span class="url" title="${escapeHtml(report.url)}">${escapeHtml(report.url)}</span>
                        <span>${report.responseStatus ?? 'no response'} &middot; ${formatTime(report.sentAt)}</span>
                    </div>
                    ${report.responseBody ? `<pre>${formatJson(report.responseBody)}</pre>` : ''}
                </div>
            `).reverse().join('')}
        `;
    },

    signature: (message) => {
        const signature = message.webhook.signature;
        const explanation = {
            valid: 'The signature matches the body and the secret in the hook settings.',
            invalid: 'The signature does not match. Check the secret, the algorithm, the encoding and the prefix, and whether the body was changed on the way.',
            missing: `The request carried no ${signature.header} header.`,
        }[signature.status] ?? '';

        return `
            <p class="signature-verdict">
                <span class="tag status-${escapeHtml(signature.status)}">${escapeHtml(signature.status)}</span>
                ${escapeHtml(explanation)}
            </p>
            <dl class="fields">
                <dt>Header</dt><dd>${escapeHtml(signature.header)}</dd>
                <dt>Received</dt><dd class="selectable">${escapeHtml(signature.received ?? '-')}</dd>
                <dt>Expected</dt><dd class="selectable">${escapeHtml(signature.expected ?? '-')}</dd>
            </dl>
        `;
    },
};

/** The payload against the limit APNs and FCM both enforce, styled like the segment meter. */
const renderPayloadMeter = (meta) => {
    const size = meta.payloadSize ?? 0;
    const limit = meta.payloadLimit ?? 4096;
    const {ratio, tone} = payloadUsage(size, limit);
    const remark = {
        ok: '',
        warn: ' &middot; close to the limit',
        over: ' &middot; over the limit: the real provider rejects this',
    }[tone];

    return `
        <div class="meter"><span class="meter-part ${tone}">
            <span class="meter-fill" style="width: ${Math.min(1, ratio) * 100}%"></span>
        </span></div>
        <p class="meter-caption${tone === 'ok' ? '' : ` ${tone}`}">
            ${size} of ${limit} bytes (${Math.round(ratio * 100)}%)${remark}
        </p>
    `;
};

const renderPushTarget = (message) => {
    const target = describeTarget(message.to);

    if (target.kind !== 'token') {
        return `<dt>${target.kind === 'topic' ? 'Topic' : 'Condition'}</dt><dd class="selectable">${escapeHtml(target.value)}</dd>`;
    }

    return `
        <dt>Device token</dt>
        <dd class="push-token">
            <span class="selectable" title="${escapeHtml(target.value)}">${escapeHtml(target.short)}</span>
            <button type="button" class="ghost small" data-copy-token>Copy</button>
        </dd>
    `;
};

const pushPanels = {
    message: (message) => `
        <div class="push-preview">
            ${renderPhone(message, appFor(message, state.pushApps ?? []))}
            <div class="push-facts">
                <h3>Delivery</h3>
                <dl class="fields">
                    ${renderPushTarget(message)}
                    ${pushFacts(message).map(([label, value]) => `
                        <dt>${escapeHtml(label)}</dt><dd class="selectable">${escapeHtml(value)}</dd>
                    `).join('')}
                    <dt>Captured</dt><dd>${formatDateTime(message.createdAt)}</dd>
                </dl>
                <h3>Payload size</h3>
                ${renderPayloadMeter(message.meta)}
            </div>
        </div>
    `,

    data: (message) => {
        const entries = Object.entries(message.meta.data ?? {});

        if (entries.length === 0) {
            return '<p class="empty">No data. This push carries only what is shown.</p>';
        }

        return `
            <h3>${plural(entries.length, 'data field')}</h3>
            ${nameValueTable(entries.map(([key, value]) => {
                const shown = dataValue(value);

                return [key, shown.json ? `<pre class="json">${highlightJson(escapeText(shown.text))}</pre>` : escapeHtml(shown.text)];
            }))}
        `;
    },

    payload: (message) => {
        const body = pushBody(message.rawRequest);

        return `
            <h3>Payload as sent</h3>
            ${body.trim() === '' ? '<p class="muted">No body.</p>' : `<pre class="json">${formatJson(body)}</pre>`}
        `;
    },
};

/** Delivery only makes sense for providers that can call the app back, so e-mail never gets the tab. */
const isMail = (message) => message.channel === 'email';

const isWebhook = (message) => message.channel === 'webhook';

/** Green when it is fine, amber when it is worth a look, red when it is not. */
const verdict = (good, acceptable) => (good ? 'ok' : (acceptable ? 'warn' : 'bad'));

const tabsFor = (message) => {
    // From what the request was to what to do with it. The hook's settings are not a tab: they
    // belong to the hook, not to this one request.
    if (isWebhook(message)) {
        const last = message.deliveryReports.at(-1);
        const signature = message.webhook.signature;

        return [
            ['message', 'Request', null],
            ['raw', 'Raw', null],
            // Whether it is switched on, coloured by how the last attempt went; the attempts are in the tab.
            ['forward', 'Forwarding', message.webhook.forwardUrl ? 'on' : 'off', message.webhook.forwardUrl ? verdict(!last || last.status === 'delivered', false) : null],
            ...(signature ? [['signature', 'Signature', signature.status, verdict(signature.status === 'valid', signature.status === 'missing')]] : []),
        ];
    }

    // What it shows, what it carries for the app, and then the request it arrived in.
    if (isPush(message)) {
        return [
            ['message', 'Preview', null],
            ['data', 'Data', Object.keys(message.meta.data ?? {}).length || null],
            ['payload', 'Payload', null],
            ['raw', 'Raw', null],
            ...(state.dlrProviders.includes(message.provider) ? [['delivery', 'Delivery', message.deliveryReports.length || null]] : []),
            ['meta', 'Meta', Object.keys(message.meta).length || null],
        ];
    }

    const tabs = [
        ['message', isMail(message) ? 'Preview' : 'Message', null],
        ['raw', isMail(message) ? 'Source' : 'Raw', null],
    ];

    if (isMail(message)) {
        // The order walks from what the message is to what is wrong with it: what it looks like,
        // what it is made of, and then the verdicts, with the conclusion of those first.
        tabs.push(['headers', 'Headers', Object.keys(message.headers ?? {}).length || null]);

        const report = state.authResults[message.id] ?? message.report;

        if (report) {
            tabs.push(['report', 'Deliverability', report.score.toFixed(1), verdict(report.score >= 8, report.score >= 6)]);
        }

        if (message.meta.spam) {
            const spam = message.meta.spam;

            // Half the threshold still leaves room; above it a real filter would act.
            tabs.push([
                'spam',
                'Spam',
                spam.score.toFixed(1),
                verdict(!spam.spam && spam.score < spam.threshold / 2, !spam.spam),
            ]);
        }

        if (message.htmlCheck) {
            const supported = message.htmlCheck.supported;

            tabs.push(['html', 'HTML check', `${Math.round(supported)}%`, verdict(supported >= 90, supported >= 70)]);
        }

        if ((message.links ?? []).length > 0) {
            const checked = state.linkResults[message.id];
            const broken = checked?.filter((link) => link.status === null || link.status >= 400).length;

            tabs.push([
                'links',
                'Links',
                checked ? `${broken}/${checked.length}` : message.links.length,
                checked ? verdict(broken === 0, broken === 0) : null,
            ]);
        }

        const attachments = (message.parts ?? []).filter((part) => part.disposition === 'attachment');

        if (attachments.length > 0) {
            tabs.push(['attachments', 'Attachments', attachments.length]);
        }
    }

    if (state.dlrProviders.includes(message.provider)) {
        tabs.push(['delivery', 'Delivery', message.deliveryReports.length || null]);
    }

    tabs.push(['meta', 'Meta', Object.keys(message.meta).length || null]);

    return tabs;
};

// Idempotent: renderDetail runs on every refresh, and this must ask DNS once per message.
const pendingAuthentication = new Set();

const loadAuthentication = async (message) => {
    if (state.authResults[message.id] || state.authFailed[message.id] || pendingAuthentication.has(message.id)) {
        return;
    }

    pendingAuthentication.add(message.id);

    try {
        const {report} = await api(`/messages/${message.id}/authentication`, {method: 'POST'});
        state.authResults = {...state.authResults, [message.id]: report};
    } catch {
        state.authFailed = {...state.authFailed, [message.id]: true};
    } finally {
        pendingAuthentication.delete(message.id);

        if (state.selectedId === message.id) {
            renderDetail(message);
        }
    }
};

// The lock screen clock ticks only while its message is on screen.
let lockClockTimer = null;

const stopLockClock = () => {
    clearInterval(lockClockTimer);
    lockClockTimer = null;
};

const startLockClock = () => {
    lockClockTimer = setInterval(() => {
        if (document.hidden) {
            return;
        }

        const now = new Date();

        el.detail.querySelectorAll('[data-lock-clock]').forEach((node) => {
            node.textContent = lockClock(now);
        });
        el.detail.querySelectorAll('[data-lock-date]').forEach((node) => {
            node.textContent = lockDate(now);
        });
        el.detail.querySelectorAll('[data-relative]').forEach((node) => {
            node.textContent = relativeTime(node.dataset.relative, now);
        });
    }, LOCK_CLOCK_MS);
};

const renderDetail = (message) => {
    const tabs = tabsFor(message);

    stopLockClock();

    // A deep link or a previous message can point at a tab this message does not have.
    if (!tabs.some(([id]) => id === state.tab)) {
        state.tab = 'message';
    }

    const push = isPush(message);
    const panelsFor = isMail(message)
        ? {...panels, ...mailPanels}
        : (isWebhook(message) ? {...panels, ...webhookPanels} : (push ? {...panels, ...pushPanels} : panels));
    const title = isMail(message)
        ? (message.meta.subject || '(no subject)')
        : (isWebhook(message) ? `${message.meta.method} ${message.meta.path ?? '/'}` : (push ? (pushHeadline(message) ?? '(data only)') : message.to));
    const source = isMail(message)
        ? recipientLabel(message)
        : (isWebhook(message) ? `hook ${message.to}` : (push ? `${appFor(message, state.pushApps ?? []).name} via ${message.provider}` : message.provider));

    el.detail.innerHTML = `
        <div class="detail-head">
            <div class="detail-title">
                <h2>${escapeHtml(title)}</h2>
                ${isWebhook(message) ? `
                    <button type="button" class="ghost" data-hook-settings="${escapeHtml(message.to)}">Hook settings</button>
                ` : ''}
            </div>
            <p class="subtitle">
                ${escapeHtml(source)} &middot;
                ${escapeHtml(message.channel)} &middot;
                ${formatDateTime(message.createdAt)} &middot; ${escapeHtml(message.status)}
            </p>
            ${message.meta.imported ? `
                <p class="imported-note">
                    <span class="tag imported">imported</span>
                    ${message.meta.filename ? `Imported from <code>${escapeHtml(message.meta.filename)}</code>, so` : 'Imported, so'}
                    the addresses come from the headers rather than from an envelope.
                </p>
            ` : ''}
        </div>
        <div class="tabs" role="tablist">
            ${tabs.map(([id, label, count, tone]) => `
                <button type="button" role="tab" data-tab="${id}" aria-selected="${state.tab === id}">
                    <span class="tab-label" data-label="${escapeHtml(label)}">${escapeHtml(label)}</span>
                    ${count ? `<span class="count${tone ? ` ${tone}` : ''}">${count}</span>` : ''}
                </button>
            `).join('')}
        </div>
        <div class="panel" role="tabpanel">${(panelsFor[state.tab] ?? panelsFor.message)(message)}</div>
    `;

    keepTabsUsable();

    if (push && state.tab === 'message') {
        startLockClock();
    }

    el.detail.querySelector('[data-copy-token]')?.addEventListener('click', async (event) => {
        const button = event.currentTarget;

        await copyText(message.to);
        button.textContent = 'Copied';
        setTimeout(() => {
            button.textContent = 'Copy';
        }, 1500);
    });

    el.detail.querySelectorAll('[data-tab]').forEach((button) => {
        button.addEventListener('click', () => {
            state.tab = button.dataset.tab;
            writeHash();
            renderDetail(message);
        });
    });

    el.detail.querySelector('#check-links')?.addEventListener('click', async () => {
        state.checkingLinks = true;
        renderDetail(message);

        try {
            const {links} = await api(`/messages/${message.id}/links`, {method: 'POST'});
            state.linkResults = {...state.linkResults, [message.id]: links};
        } finally {
            state.checkingLinks = false;
            renderDetail(message);
        }
    });

    el.detail.querySelector('[data-authentication]')?.addEventListener('click', () => {
        state.authFailed = {...state.authFailed, [message.id]: false};
        loadAuthentication(message);
    });

    if (state.tab === 'report') {
        loadAuthentication(message);
    }

    el.detail.querySelectorAll('[data-pane]').forEach((button) => {
        button.addEventListener('click', () => {
            state.sourcePane = button.dataset.pane;
            renderDetail(message);
        });
    });

    el.detail.querySelectorAll('[data-source]').forEach((button) => {
        button.addEventListener('click', () => {
            state.sourceView = button.dataset.source;
            renderDetail(message);
        });
    });

    el.detail.querySelectorAll('[data-raw]').forEach((button) => {
        button.addEventListener('click', () => {
            state.rawView = button.dataset.raw;
            renderDetail(message);
        });
    });

    el.detail.querySelectorAll('[data-body]').forEach((button) => {
        button.addEventListener('click', () => {
            state.mailBody = button.dataset.body;
            renderDetail(message);
        });
    });

    el.detail.querySelectorAll('[data-hook-settings]').forEach((button) => {
        button.addEventListener('click', () => openHookSettings(button.dataset.hookSettings));
    });

    el.detail.querySelector('[data-copy-curl]')?.addEventListener('click', async (event) => {
        const button = event.currentTarget;

        await copyText(message.webhook.curl);
        button.textContent = 'Copied';
        setTimeout(() => {
            button.textContent = 'Copy as curl';
        }, 1500);
    });

    el.detail.querySelector('[data-forward]')?.addEventListener('click', async (event) => {
        event.currentTarget.disabled = true;

        try {
            const {omittedHeaders} = await api(`/messages/${message.id}/forward`, {method: 'POST'});
            state.forwardNotes = {...state.forwardNotes, [message.id]: {omitted: omittedHeaders}};
        } catch (error) {
            state.forwardNotes = {...state.forwardNotes, [message.id]: {error: error.message}};
        }

        await openMessage(message.id);
    });

    el.detail.querySelectorAll('[data-dlr]').forEach((button) => {
        button.addEventListener('click', async () => {
            button.disabled = true;
            await api(`/messages/${message.id}/dlr`, {
                method: 'POST',
                body: JSON.stringify({status: button.dataset.dlr}),
            });
            await openMessage(message.id);
        });
    });
};

/**
 * The tab bar scrolls sideways when its tabs do not fit. Two things have to happen after every
 * render, because renderDetail() rebuilds the bar and the browser forgets where it was: the
 * selected tab has to be brought back into view, and the fade has to match what is left to
 * scroll. scrollLeft is set directly rather than through scrollIntoView, which would also move
 * whatever is scrollable above it.
 */
const keepTabsUsable = () => {
    const bar = el.detail.querySelector('.tabs');

    if (!bar) {
        return;
    }

    const updateFade = () => {
        const room = bar.scrollWidth - bar.clientWidth;

        bar.classList.toggle('fade-left', bar.scrollLeft > 4);
        bar.classList.toggle('fade-right', room > 4 && bar.scrollLeft < room - 4);
    };

    const active = bar.querySelector('[aria-selected="true"]');

    if (active) {
        const left = active.offsetLeft - bar.offsetLeft;
        const right = left + active.offsetWidth;

        if (left < bar.scrollLeft) {
            bar.scrollLeft = Math.max(0, left - 20);
        } else if (right > bar.scrollLeft + bar.clientWidth) {
            bar.scrollLeft = right - bar.clientWidth + 20;
        }
    }

    bar.addEventListener('scroll', updateFade, {passive: true});
    updateFade();
};

/**
 * The clipboard API needs a secure context, and Docksal serves plain http by default, so the old
 * way through a selected textarea is the fallback rather than an error.
 */
const copyText = async (text) => {
    if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(text);

        return;
    }

    const area = document.createElement('textarea');

    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    // Inside an open dialog, because everything outside a modal one is inert and cannot be selected.
    (document.querySelector('dialog[open]') ?? document.body).append(area);
    area.select();
    document.execCommand('copy');
    area.remove();
};

const clearDetail = () => {
    stopLockClock();
    state.selectedId = null;
    writeHash();
    el.detail.innerHTML = '<p class="empty">Select a message to inspect it.</p>';
};

/** Reflects the current selection in the url without adding a history entry per click. */
const writeHash = () => {
    // The settings overlay sits above everything else; once it closes, the url is the inbox's again.
    if (state.settings !== null) {
        const {tab, hook} = state.settings;

        history.replaceState(null, '', tab === 'hooks' && hook ? `#settings/hooks/${encodeURIComponent(hook)}` : `#settings/${tab}`);

        return;
    }

    if (state.doc !== null) {
        history.replaceState(null, '', `#docs/${state.doc}`);

        return;
    }

    const {channel, group} = state.filter;
    const parts = [
        ...(channel === '' ? [] : ['f', encodeURIComponent(channel), encodeURIComponent(group)]),
        ...(state.selectedId === null ? [] : ['m', state.selectedId, state.tab]),
    ];

    history.replaceState(null, '', parts.length === 0 ? ' ' : `#${parts.join('/')}`);
};

const openMessage = async (id) => {
    state.selectedId = id;

    const message = await api(`/messages/${id}`);

    if (isPush(message) && state.pushApps === null) {
        await loadPushApps();
    }

    renderDetail(message);

    if (!message.read) {
        const {unread} = await api(`/messages/${id}/read`, {method: 'POST'});

        state.unread = unread;
        state.signature = '';
        await refresh();
    }

    el.messages.querySelectorAll('li').forEach((item) => {
        item.setAttribute('aria-selected', String(item.dataset.id === id));
    });

    writeHash();
};

const refresh = async () => {
    const query = state.search;
    const [{messages, unread}, matches] = await Promise.all([
        api('/messages'),
        query === '' ? null : api(`/messages?q=${encodeURIComponent(query)}`),
    ]);

    // A newer search may have started while this one was out; its own refresh will fill this in.
    if (query === state.search) {
        state.searchIds = matches === null ? null : new Set(matches.messages.map((message) => message.id));
    }

    state.messages = messages;
    state.unread = unread;

    // Only rebuild the list when something changed, so polling does not fight with scrolling.
    const signature = messages.map((message) => `${message.id}:${message.status}:${message.read}`).join(',')
        + `|${state.filter.channel}|${state.filter.group}|${state.search}`
        + `|${[...(state.searchIds ?? [])].join(',')}`;

    if (signature !== state.signature) {
        state.signature = signature;
        renderList();
        renderSidebar();
        loadHooks();
    }

    renderStats();

    // Gone, or out of view after a folder or search change. Not while a newer search is still out:
    // until its server matches arrive the list only knows what the client can match by itself.
    const visible = visibleMessages();
    const hidden = query === state.search && !visible.some((message) => message.id === state.selectedId);

    if (state.selectedId && (hidden || !messages.some((message) => message.id === state.selectedId))) {
        clearDetail();
    }

    // Open the newest message on first load, so the pane is never pointlessly empty.
    if (state.selectedId === null && visible.length > 0 && !state.touched) {
        state.touched = true;
        await openMessage(visible[0].id);
    }
};

/** Hooks with settings but no requests yet exist only on the server, so the sidebar asks it. */
const loadHooks = async () => {
    try {
        const {hooks} = await api('/hooks');

        state.hooks = hooks;
        renderSidebar();

        if (state.settings?.tab === 'hooks') {
            const list = el.settings.querySelector('[data-hook-list]');

            if (list) {
                list.innerHTML = renderHookList(state.hooks, state.settings.hook, state.settings.draft);
            }
        }
    } catch {
        // The sidebar still lists every hook that received something.
    }
};

/**
 * Names and icons for the push preview, the list and the Push settings tab. A failure leaves the
 * list empty: every push still shows, under its app id and a lettered icon.
 */
const loadPushApps = async () => {
    try {
        const {apps} = await api('/push/apps');

        state.pushApps = apps;
    } catch {
        state.pushApps = [];
    }
};

/** Brings the open Push settings tab up to date without wiping a form that is being filled in. */
const showPushApps = () => {
    if (state.settings?.tab !== 'push') {
        return;
    }

    const list = el.settings.querySelector('[data-push-app-list]');

    if (list) {
        list.innerHTML = renderPushAppList(state.pushApps, state.settings.app);
    } else if (state.pushApps.length > 0) {
        // The first app turns the empty notice into the list and its form.
        renderSettingsPage();
    }
};

const loadProviders = async () => {
    const response = await api('/providers');
    const signature = JSON.stringify(response);

    // Polled every few seconds while the stream is down: re-rendering an unchanged answer would
    // rebuild an open settings tab under the cursor and take the focus with it.
    if (signature === state.providersSignature) {
        return;
    }

    state.providersSignature = signature;

    const {providers, smtp, hook, version, config} = response;

    state.endpoints = {providers, smtp, hook: hook ?? null};

    if (state.pushApps === null && providers.some((provider) => provider.channels.includes('push'))) {
        await loadPushApps();
    }
    state.config = config ?? null;
    state.version = version;
    renderArmed();
    state.dlrProviders = providers.filter((provider) => provider.deliveryReports).map((provider) => provider.id);

    // Only a real release gets the v prefix; "dev" and "dev-<sha>" stand on their own.
    el.version.textContent = /^\d/.test(version) ? `v${version}` : version;

    // A channel that can receive shows in the sidebar before anything arrived; webhooks always can.
    state.availableChannels = [
        ...new Set([...providers.flatMap((provider) => provider.channels), ...(smtp ? ['email'] : []), 'webhook']),
    ];
    renderSidebar();
};


/** The scenario table is rendered from the API, so the docs cannot drift from the code. */
const scenarioTable = () => {
    if (state.scenarios.length === 0) {
        return '';
    }

    const rows = state.scenarios
        .filter((scenario) => scenario.recipient)
        .map((scenario) => `
            <tr>
                <td><code>${escapeHtml(scenario.recipient)}</code></td>
                <td>${escapeHtml(scenario.scenario)}</td>
                <td>${escapeHtml(scenario.description)}</td>
            </tr>
        `).join('');

    return `<div class="table-scroll"><table>
        <thead><tr><th>Recipient</th><th>Scenario</th><th>What your app sees</th></tr></thead>
        <tbody>${rows}</tbody>
    </table></div>`;
};

/** Tells whoever is looking that the next request will fail, so a forgotten one-shot is not a mystery. */
const renderArmed = () => {
    const scenario = state.config?.scenario ?? null;

    el.armed.hidden = scenario === null;
    el.armed.querySelector('.armed-label').textContent = scenario === null ? '' : `Next request fails: ${readableScenario(scenario)}`;

    if (state.settings?.tab === 'sms') {
        renderSettingsPage();
    }
};

/** Says in the overlay what went wrong, with a way out even when the page itself never rendered. */
const showSettingsError = (message) => {
    if (!el.settings.querySelector('.settings-body')) {
        el.settings.innerHTML = `
            <div class="settings-head">
                <div class="settings-title">
                    <h1>Settings</h1>
                    <button type="button" class="ghost settings-close" data-close-settings aria-label="Close settings">&#x2715;</button>
                </div>
            </div>
            <div class="settings-body"></div>
        `;
    }

    const body = el.settings.querySelector('.settings-body');
    let box = body.querySelector('[data-settings-error]');

    if (!box) {
        body.insertAdjacentHTML('afterbegin', '<p class="form-error settings-error" role="alert" data-settings-error></p>');
        box = body.querySelector('[data-settings-error]');
    }

    box.textContent = message;
};

const armScenario = async (scenario) => {
    try {
        await api('/scenario', {method: 'POST', body: JSON.stringify({scenario})});
        await loadProviders();
    } catch (error) {
        // Disarming from the top bar happens with the overlay closed; the error needs somewhere to go.
        if (state.settings === null) {
            await openSettings('sms');
        }

        showSettingsError(`${scenario === null ? 'Disarming' : 'Arming'} the scenario failed: ${error.message}`);
    }
};

/**
 * The hook in the card: a saved one from the list, the draft being set up, or, for a name that
 * is neither, the defaults the server would use for it, which then become the draft.
 */
const selectedHook = async (name) => {
    if (name === null || !HOOK_NAME.test(name)) {
        return null;
    }

    const known = state.hooks.find((hook) => hook.name === name);

    if (known) {
        return known;
    }

    if (state.settings.draft?.name === name) {
        return state.settings.draft;
    }

    state.settings.draft = await api(`/hooks/${encodeURIComponent(name)}`);

    return state.settings.draft;
};

const renderSettingsPage = async () => {
    const view = state.settings;

    if (view.tab === 'hooks' && view.hook === null && state.hooks.length > 0) {
        view.hook = state.hooks[0].name;
    }

    const hook = view.tab === 'hooks' ? await selectedHook(view.hook) : null;

    if (view.tab === 'push') {
        await loadPushApps();

        if (!state.pushApps.some((app) => app.id === view.app)) {
            view.app = state.pushApps[0]?.id ?? null;
        }
    }

    el.settings.innerHTML = renderSettings({
        ...view,
        hooks: state.hooks,
        selected: view.hook,
        baseUrl: state.endpoints.hook?.baseUrl,
        providers: state.endpoints.providers,
        pushApps: state.pushApps ?? [],
        scenarios: state.scenarios,
        armed: state.config?.scenario ?? null,
        endpoints: {...state.endpoints, config: state.config, version: state.version},
    });

    const app = (state.pushApps ?? []).find((candidate) => candidate.id === view.app);
    const appForm = el.settings.querySelector('[data-push-app-form]');

    if (app && appForm) {
        mountPushAppSettings(appForm, app, {
            onChange: async (saved) => {
                el.settings.querySelector('.hook-card-head h2').textContent = saved.name;
                await loadPushApps();
                showPushApps();
                renderList();

                if (state.selectedId !== null) {
                    await openMessage(state.selectedId);
                }
            },
        });
    }

    const container = el.settings.querySelector('[data-hook-form]');

    if (hook && container) {
        mountHookSettings(container, hook, {
            onChange: async (saved) => {
                if (state.settings?.draft?.name === saved.name) {
                    state.settings.draft = null;
                    el.settings.querySelector('.hook-card-head .form-hint')?.remove();
                }

                await loadHooks();
            },
        });
    }
};

/**
 * An overlay rather than a page, so the inbox behind keeps its selection, filter and scroll, and
 * live updates keep arriving. A modal dialog brings Esc, focus and an inert page for free.
 */
const openSettings = async (tab = 'sms', hook = null) => {
    const known = settingsTab(tab);

    state.settings = {tab: known, hook, draft: state.settings?.draft ?? null, app: state.settings?.app ?? null};
    el.settingsToggle.setAttribute('aria-pressed', 'true');
    writeHash();

    try {
        await renderSettingsPage();
    } catch (error) {
        showSettingsError(`Could not load these settings: ${error.message}`);
    }

    if (!el.settings.open) {
        el.settings.showModal();
    }

    writeHash();
};

const openHookSettings = (name) => openSettings('hooks', name);

const closeSettings = () => {
    if (el.settings.open) {
        el.settings.close();
    }
};

// Every way out ends here: Esc, the close button, the backdrop.
el.settings.addEventListener('close', () => {
    state.settings = null;
    el.settingsToggle.setAttribute('aria-pressed', 'false');
    writeHash();
    el.settingsToggle.focus();
});

let lastDoc = null;

/** Markdown, not the rendered page: it is meant to be pasted into a chat, a ticket or a README. */
const copyPage = async (button) => {
    try {
        await copyText(state.docMarkdown ?? '');
        button.textContent = 'Copied';
    } catch {
        button.textContent = 'Copy failed';
    }

    setTimeout(() => {
        button.textContent = 'Copy page';
    }, 2000);
};

/** An overlay like the settings, so the inbox keeps its place behind it. */
const openDoc = async (requested) => {
    const first = el.navDocs.querySelector('[data-doc]')?.dataset.doc;
    let slug = requested;
    let page = await api(`/docs/${slug}`).catch(() => null);

    // A link from before the docs moved into a directory per channel lands on the first page.
    if (page === null && slug !== first) {
        slug = first;
        page = await api(`/docs/${slug}`);
    }

    if (page === null) {
        return;
    }

    const {markdown} = page;

    state.docMarkdown = markdown;
    state.doc = slug;
    el.docs.innerHTML = renderMarkdown(markdown, {scenarios: scenarioTable()});
    el.docs.scrollTop = 0;

    el.navDocs.querySelectorAll('button').forEach((button) => {
        button.setAttribute('aria-current', String(button.dataset.doc === slug));
    });

    if (!el.reference.open) {
        el.reference.showModal();
    }

    el.docsToggle.setAttribute('aria-pressed', 'true');
    writeHash();
};

const closeDocs = () => {
    if (el.reference.open) {
        el.reference.close();
    }
};

// Every way out ends here: Esc, the close button, the backdrop. The page is remembered for next time.
el.reference.addEventListener('close', () => {
    lastDoc = state.doc;
    state.doc = null;
    el.docsToggle.setAttribute('aria-pressed', 'false');
    writeHash();
    el.docsToggle.focus();
});

const loadDocs = async () => {
    const [{pages}, {scenarios}] = await Promise.all([api('/docs'), api('/scenarios')]);

    state.scenarios = scenarios;
    // Pages arrive in reading order, so a heading goes in wherever the group changes.
    el.navDocs.innerHTML = pages.map((page, index) => `
        ${index === 0 || pages[index - 1].group !== page.group ? `<li class="reference-group">${escapeHtml(page.group)}</li>` : ''}
        <li>
            <button type="button" data-doc="${escapeHtml(page.slug)}" aria-current="false">
                ${escapeHtml(page.title)}
            </button>
        </li>
    `).join('');
};


/**
 * Desktop notifications for captured messages.
 *
 * The Notifications API needs a secure context, and Docksal serves projects over plain http by
 * default, so the button explains that rather than silently doing nothing. Over https it works,
 * including with Docksal's self-signed certificate once you accept it.
 */
const notifications = {
    key: 'msgpit.notifications',
    queue: [],
    timer: null,

    get available() {
        return 'Notification' in window && window.isSecureContext;
    },

    get permission() {
        return this.available ? Notification.permission : 'unsupported';
    },

    get wanted() {
        try {
            return localStorage.getItem(this.key) === 'on';
        } catch {
            return false;
        }
    },

    set wanted(value) {
        try {
            localStorage.setItem(this.key, value ? 'on' : 'off');
        } catch {
            // A private window refuses storage; the choice then lasts for this page only.
        }
    },

    get active() {
        return this.available && this.permission === 'granted' && this.wanted;
    },

    render() {
        const button = el.notify;

        button.setAttribute('aria-pressed', String(this.active));

        if (!this.available) {
            button.dataset.state = 'unavailable';
            button.title = 'Desktop notifications need https. Click to reopen this page securely.';

            return;
        }

        if (this.permission === 'denied') {
            button.dataset.state = 'unavailable';
            button.title = 'Your browser is blocking notifications for this site.';

            return;
        }

        button.dataset.state = this.active ? 'on' : 'off';
        button.title = this.active ? 'Desktop notifications are on' : 'Turn on desktop notifications';
    },

    async toggle() {
        if (!this.available) {
            // http cannot ask for permission at all, so send the user somewhere that can.
            if (location.protocol === 'http:') {
                location.href = `https://${location.host}${location.pathname}${location.hash}`;
            }

            return;
        }

        if (this.permission === 'denied') {
            return;
        }

        if (this.permission === 'default') {
            this.wanted = await Notification.requestPermission() === 'granted';
            this.render();

            return;
        }

        this.wanted = !this.wanted;
        this.render();
    },

    /** Collected briefly, so one request to fifty recipients is one notification and not fifty. */
    queueMessage(message) {
        if (!this.active || !document.hidden) {
            return;
        }

        this.queue.push(message);
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.flush(), 400);
    },

    flush() {
        const queued = this.queue.splice(0);

        if (queued.length === 0) {
            return;
        }

        const single = queued.length === 1 ? queued[0] : null;
        const notification = new Notification(
            single ? `${single.provider} to ${single.to}` : `${queued.length} new messages`,
            {
                body: single ? single.body : queued.map((message) => message.to).join(', '),
                tag: 'msgpit',
                icon: document.querySelector('link[rel="icon"]')?.href,
            },
        );

        notification.onclick = () => {
            window.focus();
            notification.close();

            if (single) {
                state.touched = true;
                closeDocs();
                openMessage(single.id);
            }
        };
    },
};

const setConnection = (label, className) => {
    el.connection.textContent = label;
    el.connection.className = `connection ${className}`;
};

document.querySelector('.sidebar').addEventListener('click', (event) => {
    const settings = event.target.closest('[data-hook-settings]');

    if (settings) {
        openHookSettings(settings.dataset.hookSettings);

        return;
    }

    const caret = event.target.closest('[data-toggle-channel]');

    if (caret) {
        toggleCollapsed(caret.dataset.toggleChannel);
        renderSidebar();

        return;
    }

    const button = event.target.closest('[data-filter-channel]');

    if (!button) {
        return;
    }

    closeDocs();

    const {filterChannel: channel, filterGroup: group} = button.dataset;
    const already = state.filter.channel === channel && state.filter.group === group;

    // A second click on the open folder goes back to everything, as the old filters did.
    state.filter = already ? {channel: '', group: ''} : {channel, group};

    state.signature = '';
    writeHash();
    refresh();
});

// The logo is the way back: reference closed, filters dropped, the whole inbox again.
el.brand.addEventListener('click', (event) => {
    event.preventDefault();
    closeDocs();
    el.search.value = '';
    state.search = '';
    state.searchIds = null;
    state.filter = {channel: '', group: ''};
    state.signature = '';
    writeHash();
    refresh();
});

el.docsToggle.addEventListener('click', () => {
    openDoc(lastDoc ?? el.navDocs.querySelector('[data-doc]')?.dataset.doc);
});

el.reference.addEventListener('click', (event) => {
    // The dialog itself is only hit outside its panel, which is the backdrop.
    if (event.target === el.reference || event.target.closest('[data-close-reference]')) {
        closeDocs();

        return;
    }

    const page = event.target.closest('[data-doc]');

    if (page) {
        openDoc(page.dataset.doc);

        return;
    }

    const copy = event.target.closest('[data-copy-page]');

    if (copy) {
        copyPage(copy);
    }
});

document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
        return;
    }

    if (el.dropzone.classList.contains('failed')) {
        showDropzone(false);
    }
});

el.messages.addEventListener('click', (event) => {
    const item = event.target.closest('li');

    if (item) {
        state.touched = true;
        closeDocs();
        openMessage(item.dataset.id);
    }
});

el.docs.addEventListener('click', (event) => {
    const link = event.target.closest('a[href^="#docs/"]');

    if (link) {
        event.preventDefault();
        openDoc(link.getAttribute('href').slice('#docs/'.length));
    }
});

/**
 * The list narrows on every keystroke with what the client can match; the server's answer, which
 * also looks in headers and full bodies, follows once typing pauses.
 */
let searchTimer = null;

el.search.addEventListener('input', () => {
    state.search = el.search.value.trim();
    state.searchIds = null;
    state.signature = '';
    renderList();
    renderStats();
    clearTimeout(searchTimer);
    searchTimer = setTimeout(refresh, 250);
});

el.settingsToggle.addEventListener('click', () => (state.settings === null ? openSettings() : closeSettings()));

el.armed.addEventListener('click', () => armScenario(null));

/** One choice behind both controls, so the button and the settings tab never disagree. */
const renderThemeToggle = () => {
    const choice = storedTheme();
    const label = THEMES.find((theme) => theme.id === choice).label;
    const next = THEMES.find((theme) => theme.id === nextTheme(choice)).label;

    el.themeToggle.title = `Theme: ${label}. Click for ${next}`;
    el.themeToggle.querySelector('.sr-only').textContent = `Theme: ${label}`;
};

const setTheme = (choice) => {
    saveTheme(choice);
    renderThemeToggle();

    if (el.settings.open) {
        renderSettingsPage();
    }
};

el.themeToggle.addEventListener('click', () => setTheme(nextTheme(storedTheme())));
applyTheme(storedTheme());
renderThemeToggle();
followSystem();

el.settings.addEventListener('click', (event) => {
    // The dialog itself is only hit outside its panel, which is the backdrop.
    if (event.target === el.settings || event.target.closest('[data-close-settings]')) {
        closeSettings();

        return;
    }

    const tab = event.target.closest('[data-settings-tab]');

    if (tab) {
        openSettings(tab.dataset.settingsTab, state.settings.hook);

        return;
    }

    const hook = event.target.closest('[data-select-hook]');

    if (hook) {
        openSettings('hooks', hook.dataset.selectHook);

        return;
    }

    const app = event.target.closest('[data-select-app]');

    if (app) {
        state.settings.app = app.dataset.selectApp;
        renderSettingsPage();

        return;
    }

    const theme = event.target.closest('[data-set-theme]');

    if (theme) {
        setTheme(theme.dataset.setTheme);

        return;
    }

    const scenario = event.target.closest('[data-scenario]');

    if (scenario) {
        armScenario(scenario.dataset.scenario || null);
    }
});

el.settings.addEventListener('submit', async (event) => {
    const form = event.target.closest('.new-hook');

    if (!form) {
        return;
    }

    event.preventDefault();

    const name = form.elements.namedItem('name').value.trim();
    const error = form.querySelector('.form-error');

    if (!HOOK_NAME.test(name)) {
        error.textContent = 'A hook name is 1 to 64 letters, digits, "-" or "_".';
        error.hidden = false;

        return;
    }

    await openSettings('hooks', name);
});

el.notify.addEventListener('click', () => notifications.toggle());

el.markRead.addEventListener('click', async () => {
    const ids = visibleMessages().filter((message) => !message.read).map((message) => message.id);

    await api('/messages/read', {method: 'POST', ...(isNarrowed() ? {body: JSON.stringify({ids})} : {})});
    state.signature = '';
    await refresh();
});

// The reliable way in: a drag out of a mail client does not always carry the file itself.
el.import.addEventListener('click', () => el.importInput.click());

el.importInput.addEventListener('change', async () => {
    const files = Array.from(el.importInput.files ?? []);

    // Reset first, or picking the same file twice fires no second change event.
    el.importInput.value = '';

    if (files.length > 0) {
        await importFiles(files);
    }
});

el.clear.addEventListener('click', async () => {
    const ids = visibleMessages().map((message) => message.id);

    if (isNarrowed()) {
        await api('/messages', {method: 'DELETE', body: JSON.stringify({ids})});
    } else {
        await api('/messages', {method: 'DELETE'});
    }

    if (!isNarrowed() || ids.includes(state.selectedId)) {
        clearDetail();
    }
    state.signature = '';
    await refresh();
});

/**
 * Dropping a .eml from a mail client. The file goes up as it came off disk, because re-encoding it
 * would change the very thing the spam and html checks are asked to judge.
 *
 * Counting enter and leave rather than toggling on each: dragging over a child element fires a
 * leave for the parent, and the overlay would flicker away under the cursor.
 */
let dragDepth = 0;
let dragTimer = null;

const dragTypes = (event) => Array.from(event.dataTransfer?.types ?? []);

/**
 * Whether a drag is worth showing the overlay for. Not only "Files": a message dragged out of
 * macOS Mail announces itself as a url or as nothing at all, because the file does not exist yet
 * when the drag starts. The browser is willing to open it, so it is a file in every way that
 * matters here.
 */
const carriesFiles = (event) => {
    const types = dragTypes(event);

    return types.includes('Files') || types.includes('text/uri-list') || types.length === 0;
};

/**
 * The files in a drop, from whichever place the browser put them. `files` is empty for a drag that
 * was a promise until the moment it landed; `items` still has it then.
 */
const droppedFiles = (transfer) => {
    const files = Array.from(transfer?.files ?? []);

    if (files.length > 0) {
        return files;
    }

    return Array.from(transfer?.items ?? [])
        .filter((item) => item.kind === 'file')
        .map((item) => item.getAsFile())
        .filter((file) => file !== null);
};

const showDropzone = (visible, note = null) => {
    el.dropzone.hidden = !visible;
    el.dropzoneNote.textContent = note ?? 'They are imported and checked, not delivered';
    el.dropzone.classList.toggle('failed', note !== null);
};

const importFiles = async (files) => {
    const results = await Promise.all(files.map(async (file) => {
        try {
            const response = await fetch('/api/messages/import', {
                method: 'POST',
                headers: {'Content-Type': 'message/rfc822', 'X-Msgpit-Filename': encodeURIComponent(file.name)},
                body: await file.arrayBuffer(),
            });

            return response.ok ? null : (await response.json().catch(() => ({}))).error ?? `Import failed: ${response.status}`;
        } catch {
            return 'Import failed: msgpit did not answer';
        }
    }));

    const failed = results.filter((error) => error !== null);

    if (failed.length > 0) {
        showDropzone(true, failed[0]);

        return;
    }

    state.signature = '';
    await refresh();
};

const closeDropzone = () => {
    clearTimeout(dragTimer);
    dragTimer = null;
    dragDepth = 0;
    showDropzone(false);
};

/**
 * A drag released outside the window, or onto another application, fires neither a leave nor a
 * drop, and the overlay would then cover the whole UI until the page is reloaded. Drag events keep
 * arriving as long as the pointer is over the window, so their silence is what ends the drag.
 */
const keepDropzoneAlive = () => {
    clearTimeout(dragTimer);
    dragTimer = setTimeout(closeDropzone, DRAG_IDLE_MS);
};

// A failure tells you what to do next, so it waits to be read rather than timing out.
el.dropzone.addEventListener('click', () => {
    if (el.dropzone.classList.contains('failed')) {
        showDropzone(false);
    }
});

/**
 * Why a drop carried no file.
 *
 * macOS Mail puts a "message:" url on the drag: a pointer to the message inside Mail, by its
 * Message-ID. No bytes travel with it and only Mail can resolve it, so there is nothing here to
 * import however carefully the drop is read. Do not try again, and say so rather than failing
 * generically.
 *
 * Read here and now: outside the drop event the data is walled off and every read comes back
 * empty, which looks exactly like a drag that carried nothing.
 */
const dropFailure = (transfer) => {
    const uri = Array.from(transfer?.types ?? []).includes('text/uri-list')
        ? decodeURIComponent(String(transfer.getData('text/uri-list') ?? ''))
        : '';

    return uri.startsWith('message:')
        ? 'macOS Mail handed over a link to the message, not the message itself.\nDrag it to the Finder first, then drop the .eml here, or use Import .eml.'
        : 'Your mail client handed over no file.\nSave the message first, or use Import .eml.';
};

window.addEventListener('dragenter', (event) => {
    if (!carriesFiles(event)) {
        return;
    }

    dragDepth++;
    showDropzone(true);
    keepDropzoneAlive();
});

// Leaving through the window edge has no relatedTarget, and no further event is coming.
window.addEventListener('dragleave', (event) => {
    dragDepth = event.relatedTarget === null ? 0 : Math.max(0, dragDepth - 1);

    if (dragDepth === 0) {
        closeDropzone();
    }
});

/** Dropping text into the filter box is the browser's job, not ours. */
const dropsIntoAField = (event) => !carriesFiles(event)
    && event.target instanceof Element
    && event.target.closest('input, textarea, select') !== null;

/*
 * Unconditionally for everything else, and this is the whole trick: without it the browser
 * opens what you dropped and the page is gone. Testing the types first is too clever, because a drag out of a mail client
 * does not always say it carries a file, and by the time we know it is too late to object.
 */
window.addEventListener('dragover', (event) => {
    if (dropsIntoAField(event)) {
        return;
    }

    event.preventDefault();
    keepDropzoneAlive();
});

window.addEventListener('drop', async (event) => {
    if (dropsIntoAField(event)) {
        return;
    }

    event.preventDefault();
    closeDropzone();

    const files = droppedFiles(event.dataTransfer);

    if (files.length > 0) {
        await importFiles(files);

        return;
    }

    showDropzone(true, dropFailure(event.dataTransfer));
});

// SSE is the live path; polling only takes over while the stream is down.
let fallbackTimer = null;

/*
 * A fresh stream starts at the newest event, and the browser resumes a dropped one from its
 * Last-Event-ID by itself. Replaying history instead refreshed the list once per event ever stored.
 */
const connect = () => {
    const stream = new EventSource('/api/stream');

    stream.onopen = () => {
        clearInterval(fallbackTimer);
        fallbackTimer = null;
        setConnection('Live', 'live');

        // Covers whatever arrived between loading the list and the stream picking up.
        refresh();
    };

    stream.onmessage = (event) => {
        const payload = JSON.parse(event.data);

        // Sent only with MSGPIT_RELOAD=1, when a UI file was saved; the hash brings the view back.
        if (payload.type === 'reload') {
            location.reload();

            return;
        }

        // Armed, disarmed or used up by a request that failed on purpose and stored nothing.
        if (payload.type === 'scenario') {
            loadProviders();

            return;
        }

        state.signature = '';
        refresh();

        if (payload.type === 'message' && payload.message) {
            notifications.queueMessage(payload.message);
        }

        // A new push may come from an app nobody has seen yet, or bump a count in the settings.
        if (payload.type === 'message' && (payload.message?.channel === 'push' || state.settings?.tab === 'push')) {
            loadPushApps().then(() => {
                showPushApps();
                state.signature = '';
                refresh();
            });
        }

        // A status change on the open message should update the pane, not just the list. A read
        // does not: the pane never shows it, and opening the message is what caused it.
        if (payload.type === 'status' && payload.message?.id === state.selectedId) {
            openMessage(state.selectedId);
        }
    };

    // EventSource reconnects by itself; polling bridges the gap.
    stream.onerror = () => {
        setConnection('Polling', 'polling');
        fallbackTimer ??= setInterval(() => {
            refresh();
            loadProviders();
        }, FALLBACK_POLL_MS);
    };
};

await loadProviders();
await refresh();
await loadDocs();
notifications.render();

// Land back on whatever the url pointed at: a reference page, or a message and its tab.
if (opened.doc !== null) {
    await openDoc(opened.doc);
} else if (opened.settings !== null) {
    await openSettings(opened.settings.tab, opened.settings.hook);
} else if (opened.message !== null) {
    if (state.messages.some((message) => message.id === opened.message)) {
        await openMessage(opened.message);
    } else {
        // Cleared or pruned. Say so rather than quietly showing a different message, and keep
        // "touched" set so the next refresh does not open one either.
        el.detail.innerHTML = '<p class="empty">That message is no longer here.<br>Pick another from the list.</p>';
        state.selectedId = null;
    }
}

// Opened after load: a stream started during page load keeps the tab spinner running forever.
if (document.readyState === 'complete') {
    connect();
} else {
    window.addEventListener('load', () => setTimeout(connect, 0), {once: true});
}
