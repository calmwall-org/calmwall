/*
 * Theme: Light / Dark / System (default System = prefers-color-scheme), remembered per browser.
 * app.volt applies the saved choice before the first paint; this module switches it.
 */
const KEY = 'calmwall.theme';
export const THEMES = ['system', 'light', 'dark'];

export function savedTheme() {
    try {
        const v = window.localStorage.getItem(KEY);
        return THEMES.includes(v) ? v : 'system';
    } catch (e) {
        return 'system';
    }
}

export function applyTheme(theme) {
    if (theme === 'light' || theme === 'dark') {
        document.documentElement.dataset.theme = theme;
    } else {
        delete document.documentElement.dataset.theme;
    }
}

export function setTheme(theme) {
    applyTheme(theme);
    try {
        window.localStorage.setItem(KEY, theme);
    } catch (e) {
        // storage blocked: the theme lasts until the page is reloaded
    }
}

/** System -> Light -> Dark -> System */
export function nextTheme(theme) {
    return THEMES[(THEMES.indexOf(theme) + 1) % THEMES.length];
}
