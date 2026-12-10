/*
 * One-time message shown on the next screen (e.g. "Network created"), and refresh().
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
 * Show the current screen again (after Save, Retry, Discard): goes through the router in app.js,
 * so the flash message is shown and a failed load ends in a plain error, never in "Loading…".
 */
let refresher = null;

export function onRefresh(fn) {
    refresher = fn;
}

export function refresh() {
    return refresher ? refresher() : Promise.resolve();
}

/* the network to highlight once on the Networks page (after Create) */
let highlight = null;

export function highlightNext(uuid) {
    highlight = uuid;
}

export function takeHighlight() {
    const h = highlight;
    highlight = null;
    return h;
}
