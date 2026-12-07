/**
 * The settings form for one push app: the name and icon the lock screen preview shows. A push
 * names its app only by id, so this is where it gets a face. Self-contained, like the hook form.
 */

import {appColour, appInitial} from './push.js';

export const ICON_MAX_BYTES = 256 * 1024;

export const ICON_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/svg+xml'];

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => (
    {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char]
));

/** Said before anything is sent, so a wrong file never costs a round trip. Null when it is fine. */
export const iconProblem = (file) => {
    if (!ICON_TYPES.includes(file.type)) {
        return 'Pick a PNG, JPEG, WebP or SVG image.';
    }

    if (file.size > ICON_MAX_BYTES) {
        return `That image is ${Math.ceil(file.size / 1024)} KB; an icon can be 256 KB at most.`;
    }

    return null;
};

/** The PUT body. An empty name goes back to the derived one; an icon left untouched stays out. */
export const pushAppPayload = ({name, icon}) => ({
    name: name.trim() === '' ? null : name.trim(),
    ...(icon === undefined ? {} : {icon: icon === '' ? null : icon}),
});

/** An app icon as the list and the form show it: the uploaded one, or a letter on its colour. */
export const renderAppIcon = (app, icon = app.icon, size = '') => `
    <span class="app-icon${size ? ` ${size}` : ''}" style="${icon ? '' : `background: ${appColour(app.id)}`}">
        ${icon ? `<img src="${escapeHtml(icon)}" alt="">` : escapeHtml(appInitial(app.name))}
    </span>
`;

export const renderPushAppSettings = (app, icon = app.icon) => `
    <form class="push-app-settings" novalidate>
        <div class="form-grid">
            <label class="wide">Display name
                <input name="name" type="text" value="${escapeHtml(app.name === app.derivedName ? '' : app.name)}"
                       placeholder="${escapeHtml(app.derivedName ?? app.id)}" spellcheck="false" autocomplete="off">
            </label>
        </div>
        <p class="form-hint">Left empty, the name is derived from the app id.</p>

        <h3>Icon</h3>
        <div class="icon-row">
            ${renderAppIcon(app, icon, 'large')}
            <div class="icon-actions">
                <label class="ghost file-button">Choose image
                    <input name="icon" type="file" accept="${ICON_TYPES.join(',')}">
                </label>
                ${icon ? '<button type="button" class="ghost" data-remove-icon>Remove</button>' : ''}
            </div>
        </div>
        <p class="form-hint">PNG, JPEG, WebP or SVG, at most 256 KB. Square works best: it is shown with rounded corners.</p>

        <p class="form-error" role="alert" hidden></p>
        <div class="form-actions">
            <button type="submit" class="primary">Save</button>
            <button type="button" class="ghost danger" data-reset>Reset</button>
            <span class="form-saved" role="status"></span>
        </div>
    </form>
`;

const send = async (id, method, body = undefined) => {
    const response = await fetch(`/api/push/apps/${encodeURIComponent(id)}`, {
        method,
        headers: {'Content-Type': 'application/json'},
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        throw new Error(data.error ?? `${method} /api/push/apps/${id} failed: ${response.status}`);
    }

    return data;
};

const readDataUrl = (file) => new Promise((resolve, reject) => {
    const reader = new FileReader();

    reader.addEventListener('load', () => resolve(reader.result));
    reader.addEventListener('error', () => reject(new Error('The image could not be read.')));
    reader.readAsDataURL(file);
});

/**
 * Renders the form into a container and wires it up. The icon is held back until Save, so
 * picking one shows it at once without committing to it. Calls onChange with the saved app.
 */
export const mountPushAppSettings = (container, app, {onChange = () => {}} = {}, pending = undefined) => {
    container.innerHTML = renderPushAppSettings(app, pending === undefined ? app.icon : pending);

    const form = container.querySelector('form');
    const error = form.querySelector('.form-error');
    const saved = form.querySelector('.form-saved');

    const fail = (reason) => {
        error.textContent = reason;
        error.hidden = false;
        saved.textContent = '';
    };

    // Picking or removing an icon redraws the form; what was typed in the name has to survive it.
    const redraw = (icon) => {
        const name = form.elements.namedItem('name').value;

        mountPushAppSettings(container, app, {onChange}, icon);
        container.querySelector('input[name="name"]').value = name;
    };

    const settle = (summary, note) => {
        mountPushAppSettings(container, summary, {onChange});
        container.querySelector('.form-saved').textContent = note;
        onChange(summary);
    };

    form.elements.namedItem('icon').addEventListener('change', async (event) => {
        const file = event.target.files[0];

        if (!file) {
            return;
        }

        const problem = iconProblem(file);

        if (problem !== null) {
            event.target.value = '';
            fail(problem);

            return;
        }

        try {
            redraw(await readDataUrl(file));
        } catch (reason) {
            fail(reason.message);
        }
    });

    form.querySelector('[data-remove-icon]')?.addEventListener('click', () => redraw(''));

    form.addEventListener('submit', async (event) => {
        event.preventDefault();

        try {
            const name = form.elements.namedItem('name').value;

            settle(await send(app.id, 'PUT', pushAppPayload({name, icon: pending})), 'Saved');
        } catch (reason) {
            fail(reason.message);
        }
    });

    form.querySelector('[data-reset]').addEventListener('click', async () => {
        try {
            const reset = await send(app.id, 'DELETE');

            // Whether the API answers with the app or with nothing, a reset app looks like this.
            settle(reset?.id ? reset : {...app, name: app.derivedName ?? app.id, icon: null}, 'Back to the derived name and no icon');
        } catch (reason) {
            fail(reason.message);
        }
    });
};
