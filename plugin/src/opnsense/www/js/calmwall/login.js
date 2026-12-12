/*
 * Router login pieces for the Router login page and the setup wizard. CalmWall turns on
 * OPNsense's own two-step login; it has no login of its own.
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { button, confirmDialog, field, notice } from 'cw/ui.js';
import { qrSvg } from 'cw/qr.js';

/**
 * The password used now, asked before every login change: '' while it is still the factory
 * default (the router does not ask then), null when the person cancels.
 */
export async function currentPassword(L) {
    if (L.password_default) {
        return '';
    }
    const input = h('input', { type: 'password', autocomplete: 'current-password', class: 'cw-current-password' });
    const ok = await confirmDialog(t('Your current password'),
        h('div', null, h('p', null, t('To change the router login, type the password you use now.')),
            h('label', { class: 'cw-field' }, h('span', null, t('Current password')), input)),
        t('Continue'));
    return ok ? input.value : null;
}

/** "ABCD EFGH …": easier to type and to read from paper */
export const groups = (key) => (key.match(/.{1,4}/g) || []).join(' ');

/** what to do when the phone is lost */
export function recovery() {
    return h('div', { class: 'cw-login-recovery' },
        h('h3', null, t('If you lose your phone')),
        h('ol', null,
            h('li', null, t('Type the setup key from your printed card into a new authenticator app, or')),
            h('li', null, t('connect a screen and keyboard to the router (or open its console), log in as root and choose 3) Reset the root password. Answer "y" to set the login back to the password alone, then type a new password.'))),
        h('p', { class: 'cw-small cw-muted' }, t('After that, the router page asks for the password only. Turn two-step login on again here.')));
}

/** the printable card: keep it with the router (like the VLAN card) */
export function printCard({ host, user, seed }) {
    const w = window.open('', '_blank');
    if (!w) {
        return false;
    }
    const d = w.document;
    d.title = t('CalmWall two-step login');
    const el = (tag, text, style) => {
        const e = d.createElement(tag);
        e.textContent = text;
        if (style) {
            e.style.cssText = style; // the blank window inherits the page's CSP, which refuses style attributes
        }
        return e;
    };
    d.body.style.cssText = 'font-family: sans-serif; max-width: 34rem; margin: 2rem auto; line-height: 1.5';
    d.body.append(
        el('h1', t('Two-step login for your router'), 'font-size: 1.3rem'),
        el('p', t('Router: %s · User: %s', host || '-', user)),
        el('p', t('Setup key (type it into an authenticator app if you lose your phone):')),
        el('p', groups(seed), 'font-family: monospace; font-size: 1.25rem; letter-spacing: 0.05em; border: 1px solid #999; padding: 0.6rem'),
        el('p', t('Log in: in the password field, type the 6-digit code and then your password, with no space.')),
        el('p', t('No phone and no key: on the router console, log in as root, choose 3) Reset the root password and answer "y" to use the password alone.')),
        el('p', t('Keep this card in a safe place. Anyone with this key and your password can log in.'), 'font-size: 0.85rem; color: #566373'));
    w.print();
    return true;
}

/** a new password and its repeat; check() returns a problem or '' */
export function passwordFields(min) {
    const pass = h('input', { type: 'password', autocomplete: 'new-password', class: 'cw-input', minlength: String(min) });
    const again = h('input', { type: 'password', autocomplete: 'new-password', class: 'cw-input' });
    const a = field(t('New password'), pass, t('At least %s characters. A few words you can remember work well.', min));
    const b = field(t('The same password again'), again);
    return {
        el: h('div', { class: 'cw-password-fields' }, a.wrap, b.wrap),
        value: () => pass.value,
        repeat: () => again.value,
        check: () => {
            a.error.textContent = '';
            b.error.textContent = '';
            if (pass.value.length < min) {
                a.error.textContent = t('Use at least %s characters.', min);
                return a.error.textContent;
            }
            if (pass.value !== again.value) {
                b.error.textContent = t('The two passwords are not the same.');
                return b.error.textContent;
            }
            return '';
        },
    };
}

/**
 * Two-step login setup: start → QR + key → type a code → checked. Nothing is switched here; the
 * caller switches with security/protect once ready() is true.
 * @param login security/get "login" (user, host, others, api_users)
 */
export function twoStepSetup(login) {
    let verified = false;
    let seed = '';
    const others = login.others || [];
    const apiUsers = login.api_users || [];
    const othersBox = h('input', { type: 'checkbox', class: 'cw-others-ok' });
    const status = h('div', { 'aria-live': 'polite' });
    const qrBox = h('div', { class: 'cw-qr-box' });
    const code = h('input', { type: 'text', inputmode: 'numeric', autocomplete: 'one-time-code', maxlength: '7', class: 'cw-input cw-code-input',
        'aria-label': t('6-digit code') });
    const check = button(t('Check the code'), { kind: 'primary' });
    const steps = h('div', { class: 'cw-twostep-steps', hidden: true },
        h('p', null, t('1. Open an authenticator app on your phone (for example Google Authenticator, Microsoft Authenticator, Aegis or Yubico Authenticator) and scan this code:')),
        qrBox,
        h('p', null, t('2. Type the 6-digit code the app shows now:')),
        h('div', { class: 'cw-code-row' }, code, check),
        status);
    const start = button(t('Show the code to scan'), { kind: 'primary', onclick: async () => {
        start.disabled = true;
        const r = await api('security/totp_start', {});
        if (r.status !== 'ok') {
            status.replaceChildren(notice('error', r.message || t('Could not start.')));
            start.disabled = false;
            return;
        }
        seed = r.seed;
        const svg = await qrSvg(r.uri);
        if (svg) {
            svg.setAttribute('aria-label', t('QR code with the setup key'));
        }
        qrBox.replaceChildren(svg || '',
            h('p', { class: 'cw-small' }, t('Cannot scan? Type this setup key into the app:')),
            h('p', { class: 'cw-setup-key' }, groups(seed)),
            button(t('Print the key'), { onclick: () => printCard({ host: login.host, user: login.user, seed }) }));
        start.hidden = true;
        steps.hidden = false;
        code.focus();
    } });
    check.addEventListener('click', async () => {
        check.disabled = true;
        const r = await api('security/totp_verify', { code: code.value.replace(/\s+/g, '') });
        check.disabled = false;
        if (r.status === 'ok') {
            verified = true;
            code.disabled = true;
            check.hidden = true;
            status.replaceChildren(notice('success', r.message));
        } else {
            status.replaceChildren(notice('error', r.message || t('That code is not right.')));
        }
    });
    const el = h('div', { class: 'cw-twostep' }, start, steps,
        h('div', { class: 'cw-login-how' },
            h('p', null, t('How you log in from now on: the router page has one password field. Type the 6-digit code first, then your password, with no space:')),
            h('p', { class: 'cw-login-example' }, h('code', null, '123456'), h('code', { class: 'cw-muted' }, t('your-password')))),
        others.length ? notice('warn',
            h('p', null, t('These users have no code of their own and can no longer open the router page: %s.', others.join(', '))),
            h('label', { class: 'cw-check-inline' }, othersBox, ' ', t('I understand'))) : null,
        // users with an API key (e.g. an app or script): the API does not ask for a code
        apiUsers.length ? h('ul', { class: 'cw-api-users cw-small cw-muted' },
            apiUsers.map((u) => h('li', null, t('%s — uses an API key, not affected', u)))) : null,
        apiUsers.length ? h('p', { class: 'cw-small cw-muted' }, t('If one of them also logs in to the router page, they need their own code.')) : null,
        recovery());
    return { el, ready: () => verified, othersOk: () => others.length === 0 || othersBox.checked };
}
