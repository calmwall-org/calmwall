/*
 * one-time message shown on the next screen (e.g. "Network created"), and refresh()
 */
let message = null;
// an apply that left a change out (it was changed in OPNsense): its "applied" becomes this warning
let held = null;

// kind "not_ended": applied, some open connections stayed (drawn with "End open connections again")
export function flash(kind, text) {
    message = kind === 'success' && held ? { kind: 'warn', text: held }
        : { kind, text: kind === 'not_ended' && held ? `${held} ${text}` : text };
    held = kind === 'success' || kind === 'not_ended' ? null : held;
}

export function holdBack(text) {
    held = text || null;
}

export function takeFlash() {
    const m = message || (held ? { kind: 'warn', text: held } : null);
    message = null;
    held = null;
    return m;
}

/*
 * show the current screen again (after Save, Retry, Discard): goes through the router in app.js,
 * so the flash message is shown and a failed load ends in a plain error, never in "Loading…"
 */
let refresher = null;

export function onRefresh(fn) {
    refresher = fn;
}

export function refresh() {
    return refresher ? refresher() : Promise.resolve();
}

/* what to highlight once on the next screen: "networks:<uuid>" (the list), "network:<uuid>:<part>" (its page) */
let highlight = null;
const HIGHLIGHT_TTL = 10000;

export function highlightNext(key) {
    highlight = { key, at: Date.now() };
}

// a key for another screen stays; one left by a link that did not navigate ("Stay") expires
export function takeHighlight(prefix) {
    if (!highlight || Date.now() - highlight.at > HIGHLIGHT_TTL) {
        highlight = null;
        return null;
    }
    if (!highlight.key.startsWith(prefix)) {
        return null;
    }
    const rest = highlight.key.slice(prefix.length);
    highlight = null;
    return rest;
}
