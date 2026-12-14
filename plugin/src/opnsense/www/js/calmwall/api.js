/*
 * the only way the app talks to the router: /api/calmwall/...
 * uses the OPNsense GUI session; POST requests carry the CSRF token of the page
 */
import { holdBack } from 'cw/flash.js';
import { formatTime, t } from 'cw/i18n.js';
import { isSignedOut, signedOut } from 'cw/signedout.js';
import { safeApiPath } from 'cw/url.js';
import { localTimes } from 'cw/when.js';

let csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
// this tab, in the router's events: which page asked for a change
const TAB = Array.from(crypto.getRandomValues(new Uint8Array(4)), (b) => b.toString(16).padStart(2, '0')).join('');

/**
 * OPNsense keeps one CSRF token per session and may replace it (an OPNsense page opened in another
 * tab, or a race on the first requests after the page loaded); read the current one once more
 */
async function freshToken() {
    try {
        const html = await (await fetch('/ui/calmwall', { credentials: 'same-origin' })).text();
        const m = html.match(/<meta name="csrf-token" content="([^"]*)"/);
        return m ? m[1] : '';
    } catch (e) {
        return '';
    }
}

export class ApiError extends Error {
    constructor(message, status, body) {
        super(message);
        this.status = status;
        this.body = body;
    }
}

/**
 * opts.timeout: give up after this many ms (the confirm window polls with short tries);
 * a change that opened a confirm window resolves only after the confirm (cw/confirm.js)
 */
export async function api(path, body, opts = {}) {
    if (safeApiPath(path) === null) {
        throw new ApiError(t('The request was refused.'), 0, null);
    }
    if (isSignedOut()) {
        // the session has ended: no request; callers treat it like any failed call
        throw new ApiError(t('Your session has expired.'), 401, null);
    }
    // a save with "apply": true applies in the same request (its result comes as data.apply)
    const applies = body !== undefined && (path === 'networks/apply' || body?.apply === true);
    if (applies && !opts.direct) {
        // feedback at once; pages open it already in the click
        const { openApplying, closeApplying } = await import('cw/applying.js');
        openApplying();
        try {
            return await api(path, body, { ...opts, direct: true });
        } finally {
            closeApplying();
        }
    }
    const options = { method: body === undefined ? 'GET' : 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' } };
    let timer = null;
    if (opts.timeout) {
        const ctl = new AbortController();
        options.signal = ctl.signal;
        timer = setTimeout(() => ctl.abort(), opts.timeout);
    }
    if (body !== undefined) {
        options.headers['Content-Type'] = 'application/json';
        options.headers['X-CSRFToken'] = csrf;
        options.headers['X-CalmWall-Tab'] = TAB;
        options.body = JSON.stringify(body);
    }
    let response;
    try {
        response = await fetch(`/api/calmwall/${path}`, options);
    } catch (e) {
        throw new ApiError(t('The router does not answer. Check the connection and try again.'), 0, null);
    } finally {
        clearTimeout(timer);
    }
    if (response.status === 403 && body !== undefined && !opts.retried) {
        const token = await freshToken();
        if (token && token !== csrf) {
            csrf = token;
            return api(path, body, { ...opts, retried: true });
        }
    }
    // an ended session redirects to the login page, also as "/?url=/api/…" (after a restart)
    if (response.status === 401 || response.status === 403 || (response.redirected && !new URL(response.url).pathname.startsWith('/api/calmwall/'))) {
        signedOut(); // the session ended: CalmWall's own calm screen, then OPNsense's login page
        throw new ApiError(t('Your session has expired.'), response.status, null);
    }
    let data = null;
    try {
        data = localTimes(await response.json(), formatTime);
    } catch (e) {
        data = null;
    }
    if (!response.ok) {
        const message = data?.message || data?.errorMessage || t('The router answered with an error (%s).', response.status);
        throw new ApiError(message, response.status, data);
    }
    // any change answer can open the confirm window: its own, or its apply's after a save
    const run = data?.apply && typeof data.apply === 'object' ? data.apply : data;
    if (applies) {
        holdBack(run?.held_text);
    }
    if (body !== undefined && run?.confirm?.id) {
        const [{ waitForConfirm }, { closeApplying }] = await Promise.all([import('cw/confirm.js'), import('cw/applying.js')]);
        closeApplying(); // the confirm window takes over
        await waitForConfirm(run.confirm);
        if (run.ids_after) {
            // Active Protection follows the confirmed change on the router (cw/ids_progress.js)
            await (await import('cw/ids_progress.js')).followAfterConfirm();
        }
    }
    return data;
}
