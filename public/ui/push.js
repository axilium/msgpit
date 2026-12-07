/**
 * Captured push notifications: the lock screen they would light up and the facts behind them.
 * Rendering only, with nothing from app.js, so the pure parts can be tested under node.
 */

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => (
    {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char]
));

// Past this share of the limit a payload is worth a look: one more data field can tip it over.
const PAYLOAD_WARN_RATIO = 0.8;

export const isPush = (message) => message.channel === 'push';

/** A device token is 64 to 200 characters of noise; the ends are what tells two apart. */
export const shortenToken = (token, keep = 8) => {
    const value = String(token ?? '');

    return value.length <= keep * 2 + 3 ? value : `${value.slice(0, keep)}…${value.slice(-keep)}`;
};

/** Who a push went to: one device, everyone on a topic, or whoever matches a condition. */
export const describeTarget = (to) => {
    const value = String(to ?? '');

    if (value.startsWith('topic:')) {
        const topic = value.slice('topic:'.length);

        return {kind: 'topic', value: topic, short: `topic ${topic}`};
    }

    if (value.startsWith('condition:')) {
        const condition = value.slice('condition:'.length);

        return {kind: 'condition', value: condition, short: `condition ${condition}`};
    }

    return {kind: 'token', value, short: shortenToken(value)};
};

/** How iOS stamps a notification: "now", then minutes and hours, then the date. */
export const relativeTime = (iso, now = new Date()) => {
    const seconds = Math.max(0, (now.getTime() - new Date(iso).getTime()) / 1000);

    if (seconds < 60) {
        return 'now';
    }

    if (seconds < 3600) {
        return `${Math.floor(seconds / 60)}m ago`;
    }

    if (seconds < 86400) {
        return `${Math.floor(seconds / 3600)}h ago`;
    }

    return new Date(iso).toLocaleDateString([], {day: 'numeric', month: 'short'});
};

/** The lock screen clock carries no AM or PM, whatever the locale does elsewhere. */
export const lockClock = (now = new Date()) => new Intl.DateTimeFormat([], {hour: 'numeric', minute: '2-digit'})
    .formatToParts(now)
    .filter((part) => part.type !== 'dayPeriod')
    .map((part) => part.value)
    .join('')
    .trim();

export const lockDate = (now = new Date()) => now.toLocaleDateString([], {weekday: 'long', day: 'numeric', month: 'long'});

/** A stable hue per app id, so an app without an icon keeps its colour between messages. */
export const appColour = (id) => {
    const hash = [...String(id ?? '')].reduce((carry, char) => (carry * 31 + char.codePointAt(0)) % 360, 7);

    return `hsl(${hash} 48% 44%)`;
};

export const appInitial = (name) => (String(name ?? '').match(/[\p{L}\p{N}]/u)?.[0] ?? '?').toUpperCase();

/** The app a message came from, as /api/push/apps knows it, or what the message itself says. */
export const appFor = (message, apps = []) => apps.find((app) => app.id === message.from)
    ?? {id: message.from ?? '', name: message.meta?.app ?? message.from ?? 'App', derivedName: null, icon: null, messages: 0};

export const payloadUsage = (size, limit) => {
    const ratio = limit > 0 ? size / limit : 0;

    return {ratio, tone: ratio > 1 ? 'over' : (ratio >= PAYLOAD_WARN_RATIO ? 'warn' : 'ok')};
};

/** What iOS does with a push that has no text: set the badge, play a sound, or both. */
export const quietEffects = (meta = {}) => [
    meta.badge !== undefined && meta.badge !== null ? (meta.badge === 0 ? 'clears the badge' : `sets the badge to ${meta.badge}`) : null,
    meta.sound ? `plays the sound "${meta.sound}"` : null,
].filter((effect) => effect !== null);

const hasText = (meta = {}) => Boolean(meta.title || meta.subtitle || meta.body);

/** The title a list entry or a heading uses. Null for a data-only push, which shows nothing. */
export const pushHeadline = (message) => {
    const meta = message.meta ?? {};

    if (meta.silent) {
        return null;
    }

    if (!hasText(meta) && !message.body) {
        const effects = quietEffects(meta);

        return effects.length > 0 ? `No banner, ${effects.join(' and ')}` : '(no title)';
    }

    return meta.title || message.body || '(no title)';
};

/** A protobuf duration as FCM takes it, "3600s", read as "1h". */
export const formatDuration = (value) => {
    const match = /^(\d+(?:\.\d+)?)s$/.exec(String(value ?? ''));

    if (!match) {
        return value;
    }

    let rest = Math.round(Number(match[1]));
    const parts = [];

    for (const [unit, size] of [['d', 86400], ['h', 3600], ['m', 60], ['s', 1]]) {
        if (rest >= size) {
            parts.push(`${Math.floor(rest / size)}${unit}`);
            rest %= size;
        }
    }

    return parts.length > 0 ? parts.join(' ') : '0s';
};

/**
 * A data value as it is best read: an object, or a string that holds one, pretty-printed;
 * anything else as it came. FCM only carries strings, so JSON in a value is a common sight.
 */
export const dataValue = (value) => {
    if (typeof value !== 'string') {
        return {json: true, text: JSON.stringify(value, null, 2)};
    }

    try {
        const parsed = JSON.parse(value);

        if (parsed !== null && typeof parsed === 'object') {
            return {json: true, text: JSON.stringify(parsed, null, 2)};
        }
    } catch {
        // Plain text, which is what most values are.
    }

    return {json: false, text: value};
};

/** The JSON body of the stored request, or '' when there is none. */
export const requestBody = (rawRequest) => {
    const raw = String(rawRequest ?? '');
    const separator = raw.indexOf('\n\n');

    return separator === -1 ? '' : raw.slice(separator + 2);
};

const PLATFORMS = {apns: 'iOS, through APNs', fcm: 'Firebase Cloud Messaging'};

export const platformLabel = (provider) => PLATFORMS[provider] ?? provider;

/** Everything that changes how a push is delivered, in the order it is usually asked about. */
export const pushFacts = (message) => {
    const meta = message.meta ?? {};

    return [
        ['Platform', platformLabel(message.provider)],
        ['App id', message.from],
        ['Push type', meta.pushType],
        ['Priority', meta.priority],
        ['Collapse key', meta.collapseKey],
        ['Expiration', meta.expiration],
        ['Time to live', meta.ttl === undefined ? undefined : formatDuration(meta.ttl)],
        ['Interruption level', meta.interruptionLevel],
        ['Mutable content', meta.mutableContent ? 'yes' : undefined],
        ['Content available', meta.contentAvailable ? 'yes' : undefined],
        ['Sound', meta.sound],
        ['Badge', meta.badge],
        ['Category', meta.category],
        ['Thread id', meta.threadId],
    ].filter(([, value]) => value !== undefined && value !== null && value !== '');
};

const renderIcon = (app, badge) => `
    <span class="phone-icon" style="${app.icon ? '' : `background: ${appColour(app.id)}`}">
        ${app.icon
            ? `<img src="${escapeHtml(app.icon)}" alt="">`
            : `<span>${escapeHtml(appInitial(app.name))}</span>`}
        ${badge ? `<span class="phone-badge">${escapeHtml(badge)}</span>` : ''}
    </span>
`;

const renderNotification = (message, app, now) => {
    const meta = message.meta ?? {};

    return `
        <div class="phone-notification">
            ${renderIcon(app, meta.badge)}
            <div class="phone-content">
                <div class="phone-app">
                    <span>${escapeHtml(app.name)}</span>
                    <time data-relative="${escapeHtml(message.createdAt)}">${escapeHtml(relativeTime(message.createdAt, now))}</time>
                </div>
                ${meta.title ? `<p class="phone-title">${escapeHtml(meta.title)}</p>` : ''}
                ${meta.subtitle ? `<p class="phone-subtitle">${escapeHtml(meta.subtitle)}</p>` : ''}
                ${meta.body ? `<p class="phone-body">${escapeHtml(meta.body)}</p>` : ''}
            </div>
            ${meta.image ? `<img class="phone-image" src="${escapeHtml(meta.image)}" alt="" referrerpolicy="no-referrer">` : ''}
        </div>
    `;
};

/** The recipient's lock screen. Always an iPhone, for FCM too: it is the screen people picture. */
export const renderPhone = (message, app, now = new Date()) => {
    const meta = message.meta ?? {};
    const banner = !meta.silent && hasText(meta);
    const effects = quietEffects(meta);
    const notes = [
        meta.silent ? 'Data-only: the app receives this in the background, nothing is shown.' : null,
        !meta.silent && !banner && effects.length > 0 ? `No banner: iOS ${effects.join(' and ')}.` : null,
        meta.localized ? 'The text is a localisation key, resolved on the device. The phone shows the key.' : null,
    ].filter((note) => note !== null);

    return `
        <figure class="phone">
            <div class="phone-device">
                <div class="phone-wallpaper"></div>
                <div class="phone-island"></div>
                <div class="phone-screen">
                    <div class="phone-clock">
                        <span data-lock-date>${escapeHtml(lockDate(now))}</span>
                        <strong data-lock-clock>${escapeHtml(lockClock(now))}</strong>
                    </div>
                    ${banner ? renderNotification(message, app, now) : ''}
                    <div class="phone-home"></div>
                </div>
            </div>
            ${notes.map((note) => `<figcaption class="phone-note">${escapeHtml(note)}</figcaption>`).join('')}
        </figure>
    `;
};
