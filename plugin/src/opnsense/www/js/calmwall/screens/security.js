/*
 * Router login. Two-step login is switched only after the router checked a code, then confirmed
 * by logging in again; the old login comes back by itself if that does not work.
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { button, card, confirmDialog, loading, notice, pageHeader } from 'cw/ui.js';
import { flash, refresh } from 'cw/flash.js';
import { currentPassword, passwordFields, recovery, twoStepSetup } from 'cw/login.js';

export async function render(el) {
    el.replaceChildren(loading());
    const r = await api('security/get');
    if (r.status !== 'ok') {
        el.replaceChildren(notice('error', r.message || t('The router login could not be read.')));
        return;
    }
    const L = r.login;
    const status = h('div', { 'aria-live': 'polite' });
    const say = (kind, text) => status.replaceChildren(notice(kind, text));

    // two-step login
    let twoStep;
    if (L.two_step === 'on') {
        twoStep = card({ class: 'cw-security-twostep' },
            h('h2', null, t('Two-step login')),
            h('p', null, h('span', { class: 'cw-online-dot is-on', 'aria-hidden': 'true' }), ' ', t('On: the router page asks for a code from your phone and your password.')),
            h('p', { class: 'cw-small cw-muted' }, t('In the password field: the 6-digit code first, then your password, with no space.')),
            recovery(),
            button(t('Turn off two-step login'), { onclick: async () => {
                const ok = await confirmDialog(t('Turn off two-step login?'),
                    h('p', null, t('The router page asks for the password only again. Anyone who learns it can change your router.')),
                    t('Turn off'), 'danger');
                const current = ok ? await currentPassword(L) : null;
                if (current !== null) {
                    const res = await api('security/off', { current });
                    flash(res.status === 'ok' ? 'success' : 'error', res.message || t('Not changed.'));
                    await refresh();
                }
            } }));
    } else {
        const setup = twoStepSetup(L);
        const on = button(t('Turn on two-step login'), { kind: 'primary', onclick: async () => {
            if (!setup.ready()) {
                say('error', t('Type a code from your authenticator app first. Nothing is switched before the router has checked one.'));
                return;
            }
            if (!setup.othersOk()) {
                say('error', t('Tick "I understand" for the users listed, or give them a code first.'));
                return;
            }
            const current = await currentPassword(L);
            if (current === null) {
                return;
            }
            on.disabled = true;
            const res = await api('security/protect', { two_step: '1', others_ok: setup.othersOk() ? '1' : '0', current });
            if (res.status !== 'ok') {
                say('error', res.message || t('Not changed.'));
                on.disabled = false;
            }
        } });
        twoStep = card({ class: 'cw-security-twostep' },
            h('h2', null, t('Two-step login')),
            L.two_step === 'weak'
                ? notice('warn', t('The router page also accepts the password alone: another login method is selected next to the code. Turn two-step login on again to fix it.'))
                : h('p', null, t('Off. With two-step login, anyone who learns your password also needs your phone.')),
            setup.el,
            h('p', { class: 'cw-small cw-muted' }, t('After you turn it on, you log in again. If that does not work within 5 minutes, the old login comes back by itself.')),
            on);
    }

    // password
    const pw = passwordFields(L.min_password);
    const savePw = button(t('Save the new password'), { kind: L.password_default ? 'primary' : 'secondary', onclick: async () => {
        if (pw.check()) {
            return;
        }
        const current = await currentPassword(L);
        if (current === null) {
            return;
        }
        savePw.disabled = true;
        const res = await api('security/protect', { password: pw.value(), repeat: pw.repeat(), current });
        if (res.status !== 'ok') {
            say('error', res.message || t('Not changed.'));
            savePw.disabled = false;
        }
    } });
    const password = card({ class: 'cw-security-password' },
        h('h2', null, t('Password')),
        L.password_default
            ? notice('error', t('The admin password is still the installer\'s default. Anyone who knows it can change your router.'))
            : L.password_default === false ? h('p', null, t('The password of %s was changed from the installer\'s default.', L.user || 'root'))
                : h('p', null, t('Whether the password of %s was changed could not be read.', L.user || 'root')),
        pw.el, savePw,
        h('p', { class: 'cw-small cw-muted' }, t('After saving, you log in again with the new password. If that does not work within 5 minutes, the old password comes back by itself.')));

    // session timeout
    const session = card({ class: 'cw-security-session' },
        h('h2', null, t('Log out when not used')),
        h('p', null, t('The router page logs you out after %s minutes without activity.', L.session)),
        L.session > L.recommended_session
            ? [h('p', { class: 'cw-small cw-muted' }, t('We recommend %s minutes, so a forgotten open page does not stay usable.', L.recommended_session)),
                button(t('Use %s minutes', L.recommended_session), { onclick: async (e) => {
                    const current = await currentPassword(L);
                    if (current === null) {
                        return;
                    }
                    e.target.disabled = true;
                    const res = await api('security/session', { minutes: L.recommended_session, current });
                    flash(res.status === 'ok' ? 'success' : 'error', res.message || t('Not changed.'));
                    await refresh();
                } })]
            : null);

    // where the router page opens
    const reach = r.reach;
    const others = Object.values(reach.others || {});
    const where = card({ class: 'cw-security-where' },
        h('h2', null, t('Where the router page opens')),
        h('p', null, t('From: %s. Never from the internet.', reach.open.join(', '))),
        others.length
            ? [notice('warn', t('It also opens from networks that are not Trusted: %s. Devices there can try to log in to your router.', others.join(', '))),
                button(t('Only from trusted networks'), { kind: 'primary', onclick: async (e) => {
                    e.target.disabled = true;
                    const res = await api('security/trusted_only', { apply: true });
                    if (!res.apply) {
                        say('error', res.message);
                        e.target.disabled = false;
                        return;
                    }
                    const applied = res.apply;
                    flash(applied.status === 'ok' ? 'success' : 'error', applied.status === 'ok'
                        ? t('The router page now opens only from trusted networks.')
                        : (applied.message || t('The change could not be applied.')));
                    await refresh();
                } })]
            : h('p', { class: 'cw-small cw-muted' }, t('Only the LAN and Trusted networks. Guest and smart-device networks cannot open it.')));

    el.replaceChildren(
        pageHeader(t('Router login'), t('Who can change your router, and how they log in. These are OPNsense\'s own login features; CalmWall turns them on safely.')),
        status, twoStep, password, session, where,
        card({ class: 'cw-security-cert' },
            h('h2', null, t('The browser warning')),
            h('p', null, t('Your browser may say the router page is "not secure" or "not private". That is expected: the router made its own certificate, and no public authority can confirm a home address like this. The connection is still encrypted.')),
            h('p', { class: 'cw-small cw-muted' }, t('Check that the address is your router\'s (%s), then continue.', location.host))));
}
