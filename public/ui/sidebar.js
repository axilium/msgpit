/**
 * The sidebar as folders: a channel, then who sent it. That is how a message is looked for: what did
 * the app push, what did the mailer send, what reached this hook. The provider is a detail beside it.
 */

export const CHANNELS = [
    {id: 'sms', label: 'SMS'},
    {id: 'email', label: 'Email'},
    {id: 'push', label: 'Push'},
    {id: 'whatsapp', label: 'WhatsApp'},
    {id: 'webhook', label: 'Webhooks'},
];

/** "Name <a@b.example>" and "a@b.example" both give b.example. */
export const emailDomain = (address) => {
    const match = String(address ?? '').match(/@([^\s>]+)/);

    return match ? match[1].toLowerCase() : '(no sender)';
};

/** The folder inside a channel a message belongs to. */
export const groupOf = (message) => {
    switch (message.channel) {
        case 'email':
            return emailDomain(message.from);
        case 'webhook':
            return message.to;
        default:
            return message.from || '(no sender)';
    }
};

const tally = (messages) => ({
    total: messages.length,
    unread: messages.filter((message) => !message.read).length,
});

/**
 * Channels in a fixed order, each with its groups sorted by name. A channel shows when it holds
 * messages or can receive them, so a new project still sees where things will land.
 *
 * @param {Array} messages
 * @param {{available?: string[], extraGroups?: Object<string, string[]>}} options extraGroups adds
 *        groups that exist without messages yet, such as a configured hook.
 */
export const buildTree = (messages, {available = [], extraGroups = {}} = {}) => CHANNELS
    .map((channel) => {
        const inChannel = messages.filter((message) => message.channel === channel.id);
        const names = [...new Set([...inChannel.map(groupOf), ...(extraGroups[channel.id] ?? [])])]
            .sort((left, right) => left.localeCompare(right));

        const groups = names.map((name) => {
            const inGroup = inChannel.filter((message) => groupOf(message) === name);
            const providers = [...new Set(inGroup.map((message) => message.provider))];

            return {name, ...tally(inGroup), providers};
        });

        return {...channel, ...tally(inChannel), groups};
    })
    .filter((channel) => channel.total > 0 || channel.groups.length > 0 || available.includes(channel.id));

export const matchesFilter = (message, filter) => {
    if (filter.channel && message.channel !== filter.channel) {
        return false;
    }

    return !filter.group || groupOf(message) === filter.group;
};

const COLLAPSED_KEY = 'msgpit.sidebar.collapsed';

export const collapsedChannels = (storage = globalThis.localStorage) => {
    try {
        const stored = JSON.parse(storage?.getItem(COLLAPSED_KEY) ?? '[]');

        return new Set(Array.isArray(stored) ? stored : []);
    } catch {
        return new Set();
    }
};

export const toggleCollapsed = (channel, storage = globalThis.localStorage) => {
    const collapsed = collapsedChannels(storage);

    if (collapsed.has(channel)) {
        collapsed.delete(channel);
    } else {
        collapsed.add(channel);
    }

    storage?.setItem(COLLAPSED_KEY, JSON.stringify([...collapsed]));

    return collapsed;
};
