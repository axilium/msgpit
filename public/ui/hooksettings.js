/**
 * The settings form for one webhook receiver: what msgpit answers, where it forwards to and which
 * signature it checks. Self-contained so it can live in any container, with nothing from app.js.
 */

export const ALGORITHMS = ['sha1', 'sha256', 'sha512'];

export const ENCODINGS = ['hex', 'base64'];

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => (
    {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char]
));

/** Mirrors Receiver::forwardUrlFromEnvironment, so the hint names the variable that is read. */
export const forwardVariable = (name) => `MSGPIT_HOOK_${String(name).toUpperCase().replaceAll('-', '_')}_FORWARD`;

// The API only takes JSON integers. Anything else goes as typed, so the API can say what is wrong.
const integer = (value) => (/^\s*-?\d+\s*$/.test(value) ? Number.parseInt(value, 10) : value);

/** Turns the form fields into the PUT body. An empty secret is left out, which keeps the stored one. */
export const hookPayload = (fields) => ({
    status: integer(fields.status),
    contentType: fields.contentType.trim(),
    body: fields.body,
    delay: integer(fields.delay),
    cors: fields.cors,
    forwardUrl: fields.forwardUrl.trim() === '' ? null : fields.forwardUrl.trim(),
    signature: fields.signatureEnabled
        ? {
            header: fields.header.trim(),
            algorithm: fields.algorithm,
            encoding: fields.encoding,
            prefix: fields.prefix,
            ...(fields.secret === '' ? {} : {secret: fields.secret}),
        }
        : null,
});

const options = (values, selected) => values
    .map((value) => `<option value="${value}"${value === selected ? ' selected' : ''}>${value}</option>`)
    .join('');

export const renderHookSettings = (hook) => {
    const settings = hook.settings;
    const signature = settings.signature;
    const variable = forwardVariable(hook.name);

    return `
        <form class="hook-settings" novalidate>
            <h3>Response</h3>
            <div class="form-grid">
                <label>Status
                    <input name="status" type="number" min="100" max="599" value="${escapeHtml(settings.status)}">
                </label>
                <label>Delay in seconds
                    <input name="delay" type="number" min="0" max="30" value="${escapeHtml(settings.delay)}">
                </label>
                <label class="wide">Content type
                    <input name="contentType" type="text" value="${escapeHtml(settings.contentType)}" spellcheck="false">
                </label>
                <label class="wide">Body
                    <textarea name="body" rows="5" spellcheck="false">${escapeHtml(settings.body)}</textarea>
                </label>
                <label class="check wide">
                    <input name="cors" type="checkbox"${settings.cors ? ' checked' : ''}>
                    Allow cross-origin requests, answering preflights with 204
                </label>
            </div>
            <p class="form-hint">
                One request can ask for something else:
                <code>?msgpit-status=503&amp;msgpit-delay=5</code> on the hook url. Those two
                parameters are left out of what is stored and forwarded.
            </p>

            <h3>Forwarding</h3>
            <label class="wide">Forward to
                <input name="forwardUrl" type="url" value="${escapeHtml(settings.forwardUrl ?? '')}"
                       placeholder="http://web/webhooks" spellcheck="false">
            </label>
            <p class="form-hint">
                ${hook.environmentForwardUrl
                    ? `<code>${variable}</code> is set to <code>${escapeHtml(hook.environmentForwardUrl)}</code>.
                       A url here wins over it; left empty, that one is used.`
                    : `Left empty, requests stay here. <code>${variable}</code> in msgpit's environment does
                       the same, and a url here wins over it.`}
                The path after the hook name and the query are added to it.
            </p>

            <h3>Signature</h3>
            <label class="check">
                <input name="signatureEnabled" type="checkbox"${signature ? ' checked' : ''}>
                Check an HMAC signature on every request
            </label>
            <fieldset class="form-grid"${signature ? '' : ' disabled'}>
                <label>Header
                    <input name="header" type="text" value="${escapeHtml(signature?.header ?? '')}"
                           placeholder="X-Signature" spellcheck="false">
                </label>
                <label>Prefix
                    <input name="prefix" type="text" value="${escapeHtml(signature?.prefix ?? '')}"
                           placeholder="sha256=" spellcheck="false">
                </label>
                <label>Algorithm
                    <select name="algorithm">${options(ALGORITHMS, signature?.algorithm ?? 'sha256')}</select>
                </label>
                <label>Encoding
                    <select name="encoding">${options(ENCODINGS, signature?.encoding ?? 'hex')}</select>
                </label>
                <label class="wide">Secret
                    <input name="secret" type="password" autocomplete="off"
                           placeholder="${signature?.secretSet ? 'unchanged' : 'required'}">
                </label>
            </fieldset>

            <p class="form-error" role="alert" hidden></p>
            <div class="form-actions">
                <button type="submit" class="primary">Save</button>
                <button type="button" class="ghost danger" data-reset>Reset to defaults</button>
                <span class="form-saved" role="status"></span>
            </div>
        </form>
    `;
};

const readFields = (form) => {
    const value = (name) => form.elements.namedItem(name).value;
    const checked = (name) => form.elements.namedItem(name).checked;

    return {
        status: value('status'),
        contentType: value('contentType'),
        body: value('body'),
        delay: value('delay'),
        cors: checked('cors'),
        forwardUrl: value('forwardUrl'),
        signatureEnabled: checked('signatureEnabled'),
        header: value('header'),
        algorithm: value('algorithm'),
        encoding: value('encoding'),
        prefix: value('prefix'),
        secret: value('secret'),
    };
};

const send = async (name, method, body = undefined) => {
    const response = await fetch(`/api/hooks/${encodeURIComponent(name)}`, {
        method,
        headers: {'Content-Type': 'application/json'},
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new Error(data.error ?? `${method} /api/hooks/${name} failed: ${response.status}`);
    }

    return data;
};

/** Renders the form into a container and wires it up. Calls onChange with the saved summary. */
export const mountHookSettings = (container, hook, {onChange = () => {}} = {}) => {
    container.innerHTML = renderHookSettings(hook);

    const form = container.querySelector('form');
    const error = form.querySelector('.form-error');
    const saved = form.querySelector('.form-saved');

    const settle = (summary, note) => {
        mountHookSettings(container, summary, {onChange});
        container.querySelector('.form-saved').textContent = note;
        onChange(summary);
    };

    const fail = (reason) => {
        error.textContent = reason;
        error.hidden = false;
        saved.textContent = '';
    };

    form.elements.namedItem('signatureEnabled').addEventListener('change', (event) => {
        form.querySelector('fieldset').disabled = !event.target.checked;
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        try {
            settle(await send(hook.name, 'PUT', hookPayload(readFields(form))), 'Saved');
        } catch (reason) {
            fail(reason.message);
        }
    });

    form.querySelector('[data-reset]').addEventListener('click', async () => {
        try {
            settle(await send(hook.name, 'DELETE'), 'Back to the defaults');
        } catch (reason) {
            fail(reason.message);
        }
    });
};
