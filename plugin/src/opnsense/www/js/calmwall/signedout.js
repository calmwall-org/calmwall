/*
 * "You were signed out": a calm screen that sends no request. OPNsense's login form drops the
 * #page, so the page to return to is kept in sessionStorage (takeReturn).
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { button } from 'cw/ui.js';

const RETURN = 'calmwall.return';
/** the router page: OPNsense shows its login form here while nobody is logged in */
export const LOGIN_URL = '/ui/calmwall?signin=1';

let shown = null;

/** the session has ended: api.js sends nothing more, so a late check never hits it */
export function isSignedOut() {
    return shown !== null;
}

/** the code + password hint (two-step login): code first, no space */
export function codeHint() {
    return [h('p', null, t('In the password field, type the 6-digit code from your app and then your password, with no space:')),
        h('p', { class: 'cw-login-example' }, h('code', null, '123456'), h('code', { class: 'cw-muted' }, t('your-password')))];
}

export function goToLogin(returnTo) {
    try {
        sessionStorage.setItem(RETURN, returnTo || location.hash || '#/overview');
    } catch (e) {
        // storage blocked: the login still works, CalmWall then opens on the Overview
    }
    window.location.assign(LOGIN_URL);
}

/** after the login: the page the person was on (or Router login after "Log in again"), once */
export function takeReturn() {
    try {
        const hash = sessionStorage.getItem(RETURN);
        sessionStorage.removeItem(RETURN);
        return hash && /^#\/[\w/-]*$/.test(hash) ? hash : null;
    } catch (e) {
        return null;
    }
}

/**
 * "Log out": ends the OPNsense session (its own logout link, the same as its menu
 * "Logout"), then the calm screen with [Sign in again]. Unsaved changes ask first (app.js).
 */
export async function logOut() {
    // OPNsense answers a logout with a redirect to its login page; anything else is not a logout
    let answered = false;
    try {
        const r = await fetch('/index.php?logout', { credentials: 'same-origin', redirect: 'manual' });
        answered = r.type === 'opaqueredirect' || r.ok;
    } catch (e) {
        answered = false;
    }
    signedOut({ force: true, title: t('You were signed out'),
        lead: [h('p', null, answered ? t('You logged out of the router. Nobody can use this page without logging in again.')
            : t('The router did not answer. Your login ends by itself after the time set on Router login.'))],
        returnTo: '#/overview' });
}

/**
 * @param o.title, o.lead (nodes), o.codeHint (bool), o.returnTo (#hash), o.after (seconds),
 *   o.class, o.force (replaces a plain screen already shown)
 */
export function signedOut(o = {}) {
    if (shown && !o.force) {
        return;
    }
    shown?.remove();
    const count = h('p', { class: 'cw-small cw-muted cw-signedout-count', 'aria-live': 'polite' });
    const box = h('div', { class: `cw-modal cw-signedout ${o.class || ''}`.trim(), role: 'alertdialog', 'aria-label': o.title || t('You were signed out') },
        h('h2', null, o.title || t('You were signed out')),
        ...(o.lead || [h('p', null, t('For your safety the router ends a login after a while without activity. Sign in again to go on where you were.'))]),
        ...(o.codeHint ? codeHint() : [h('p', { class: 'cw-small cw-muted' },
            t('If two-step login is on: in the password field, type the 6-digit code from your app and then your password, with no space.'))]),
        count,
        h('div', { class: 'cw-modal-actions' }, button(o.button || t('Sign in again'), { kind: 'primary', onclick: () => goToLogin(o.returnTo) })));
    shown = h('div', { class: 'cw-confirm-overlay cw-modal-overlay-keep' }, box);
    document.body.append(shown);
    if (o.after) {
        const end = Date.now() + o.after * 1000;
        const tick = () => {
            const left = Math.ceil((end - Date.now()) / 1000);
            if (left <= 0) {
                count.textContent = t('Opening the login page…');
                goToLogin(o.returnTo);
                return;
            }
            count.textContent = t('Opening the login page in %s s…', left);
            setTimeout(tick, 250);
        };
        tick();
    }
}
