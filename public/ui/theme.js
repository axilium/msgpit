/**
 * Light, dark or whatever the system says. The choice lives in localStorage and is resolved to
 * `data-theme` on the root element, which is the only thing the stylesheet looks at. index.html
 * resolves it once more inline before the first paint, so a dark page never flashes light.
 */

export const THEMES = [
    {id: 'auto', label: 'Auto'},
    {id: 'light', label: 'Light'},
    {id: 'dark', label: 'Dark'},
];

const STORAGE_KEY = 'msgpit.theme';

export const storedTheme = (storage = globalThis.localStorage) => {
    try {
        const stored = storage?.getItem(STORAGE_KEY);

        return THEMES.some((theme) => theme.id === stored) ? stored : 'auto';
    } catch {
        return 'auto';
    }
};

export const resolveTheme = (choice, prefersDark) => {
    if (choice === 'auto') {
        return prefersDark ? 'dark' : 'light';
    }

    return choice;
};

/** Auto, light, dark and round again: the order the top bar button walks through. */
export const nextTheme = (choice) => {
    const index = THEMES.findIndex((theme) => theme.id === choice);

    return THEMES[(index + 1) % THEMES.length].id;
};

const darkQuery = () => globalThis.matchMedia?.('(prefers-color-scheme: dark)');

export const applyTheme = (choice, root = globalThis.document?.documentElement) => {
    root?.setAttribute('data-theme', resolveTheme(choice, darkQuery()?.matches ?? false));
    root?.setAttribute('data-theme-choice', choice);
};

export const saveTheme = (choice, storage = globalThis.localStorage) => {
    try {
        storage?.setItem(STORAGE_KEY, choice);
    } catch {
        // Private browsing may refuse storage; the theme still applies for this page.
    }

    applyTheme(choice);
};

/** Keeps "auto" following the system when it switches at sunset. */
export const followSystem = (onChange) => {
    darkQuery()?.addEventListener('change', () => {
        applyTheme(storedTheme());
        onChange?.();
    });
};
