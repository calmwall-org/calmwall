/*
 * remove CalmWall: by default every setting stays as normal OPNsense settings; a stop or pause is
 * lifted only when asked, since lifting it opens access; the app's files go last
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { button, card, confirmDialog, loading, notice, pageHeader } from 'cw/ui.js';
import { typedConfirm } from 'cw/screens/updates.js';

const WORD = 'remove';

/** "Lift the Emergency stop and remove": unchecked, and only shown when something is on */
function liftChoice(traps, onchange) {
    if (!traps.stop && !traps.paused.length) {
        return null;
    }
    const what = traps.stop ? t('Lift the Emergency stop and remove') : t('Give the internet back to %s and remove', traps.paused.join(', '));
    return h('label', { class: 'cw-check cw-leave-lift' }, h('input', { type: 'checkbox', onchange: (e) => onchange(e.target.checked) }), ' ', what);
}

/** backup → Clean up → Remove the app, then the last screen (no API: the app is gone) */
function progress(el) {
    const steps = [t('Backup'), t('Clean up'), t('Remove the app')].map((s) => h('li', { class: 'cw-progress-step' },
        h('span', { class: 'cw-progress-mark', 'aria-hidden': 'true' }), h('span', null, s)));
    el.replaceChildren(card({ class: 'cw-form-section cw-leave-progress' }, h('h2', null, t('Removing CalmWall…')),
        h('ol', { class: 'cw-progress-steps' }, steps)));
    return (i) => steps.forEach((s, j) => { s.classList.toggle('is-done', j < i); s.classList.toggle('is-current', j === i); });
}

function removed(el, stays) {
    el.replaceChildren(card({ class: 'cw-form-section cw-leave-done' }, h('h2', null, t('CalmWall is being removed')),
        h('p', null, t('OPNsense removes the app now; this takes about a minute. Then this page no longer works: open OPNsense\'s dashboard.')),
        stays?.length ? h('ul', null, stays.map((s) => h('li', null, s))) : null,
        h('p', null, h('a', { href: '/', class: 'cw-btn cw-btn-primary' }, t('Open the OPNsense dashboard')))));
}

async function removeApp(el, stays, at) {
    at(2);
    const r = await api('leave/remove', {});
    if (r.status !== 'ok') {
        el.prepend(notice('error', r.message || t('The app could not be removed.')));
        return;
    }
    removed(el, stays);
}

export async function render(el) {
    el.replaceChildren(pageHeader(t('Remove CalmWall'), t('You can remove CalmWall at any time, and your internet keeps working.')), loading());
    const p = await api('leave/preview');
    const main = h('div', { class: 'cw-leave-main' });
    let lift = false;
    let warnOnly = false;
    const blocked = p.blockers.length > 0;
    const staysNow = () => (warnOnly ? p.stays_alert : p.stays);
    const staysList = h('ul', null);
    const drawStays = () => staysList.replaceChildren(...staysNow().map((s) => h('li', null, s)));
    drawStays();

    const keepBtn = button(t('Remove CalmWall, keep my network'), { kind: 'primary', disabled: blocked, onclick: async () => {
        const ok = await confirmDialog(t('Remove CalmWall?'), h('div', null, h('p', null, t('A backup is made first. Then OPNsense removes the CalmWall app.')),
            h('ul', null, staysNow().map((s) => h('li', null, s)))), t('Remove CalmWall'), 'danger');
        if (!ok) {
            return;
        }
        const at = progress(main);
        at(0);
        const r = await api('leave/run', { mode: 'keep', lift: lift ? '1' : '0', warn_only: warnOnly ? '1' : '0' });
        if (r.status !== 'ok') {
            await render(el);
            el.querySelector('.cw-leave-main')?.prepend(notice('error', r.message));
            return;
        }
        await removeApp(main, r.stays, at);
    } });
    const keep = card({ class: 'cw-form-section cw-leave-keep' }, h('h2', null, t('Remove CalmWall, keep my network')),
        h('p', null, t('Recommended. Only the CalmWall app goes.')),
        staysList,
        liftChoice(p.traps, (v) => { lift = v; }),
        p.advanced && p.ids_blocking ? h('label', { class: 'cw-check' }, h('input', { type: 'checkbox', onchange: (e) => { warnOnly = e.target.checked; drawStays(); } }), ' ',
            t('Switch Active Protection to warn only (it then never blocks traffic by mistake without CalmWall\'s watchdog)')) : null,
        h('div', { class: 'cw-form-actions' }, keepBtn));

    const consoleWay = h('p', { class: 'cw-small cw-muted' }, t('When this page does not open: on the router\'s console choose 8 (Shell) and run "configctl firmware remove os-calmwall". It never lifts an Emergency stop or a pause.'));
    main.replaceChildren(...(blocked ? [notice('warn', h('span', null, ...p.blockers.map((b) => h('span', { class: 'cw-block' }, b))))] : []), keep,
        p.advanced ? everything(el, main, p, blocked) : null, consoleWay);
    el.replaceChildren(pageHeader(t('Remove CalmWall'), t('You can remove CalmWall at any time, and your internet keeps working.')), main);
}

/** Advanced: everything CalmWall made goes, exactly the list shown; the LAN and admin access stay */
function everything(el, main, p, blocked) {
    let lift = false;
    let plan = p.everything;
    const list = h('div', { class: 'cw-leave-list' });
    const btn = button(t('Remove everything CalmWall made'), { kind: 'danger' });
    const draw = () => {
        const errors = plan?.errors || [];
        list.replaceChildren(plan?.status !== 'ok' ? notice('error', plan?.message || t('The list could not be made.'))
            : h('ul', null, plan.lines.map((l) => h('li', null, l))),
        ...(errors.length ? [notice('error', h('span', null, t('This cannot be removed now:'), ' ', errors.join(' ')))] : []));
        btn.disabled = blocked || plan?.status !== 'ok' || errors.length > 0;
    };
    btn.addEventListener('click', async () => {
        const typed = typedConfirm(WORD, 'cw-leave-confirm');
        const ok = await confirmDialog(t('Remove everything CalmWall made?'), h('div', null,
            h('p', null, t('Exactly the list on this page is deleted. A backup is made first; confirm the change within 2 minutes, otherwise everything goes back. Then OPNsense removes the app.')),
            h('p', null, t('The LAN, the router login and rules added by hand in OPNsense stay.')), ...typed.field),
        t('Remove everything'), 'danger', { gate: typed.gate });
        if (!ok) {
            return;
        }
        const r = await api('leave/run', { mode: 'everything', lift: lift ? '1' : '0', digest: plan.digest, word: typed.value() });
        if (r.status !== 'ok') {
            if (r.changed) {
                plan = (await api(`leave/preview?lift=${lift ? 1 : 0}`)).everything;
                draw();
            }
            main.prepend(notice('error', r.message));
            return;
        }
        const at = progress(main);
        at(1);
        // the usual apply: the confirm window, Undo through Backups
        const applied = await api('networks/apply', {});
        if (applied.status !== 'ok') {
            await render(el);
            el.querySelector('.cw-leave-main')?.prepend(notice('error', applied.message || t('The change could not be applied.')));
            return;
        }
        await removeApp(main, r.stays || [], at);
    });
    draw();
    return card({ class: 'cw-form-section cw-leave-everything' }, h('h2', null, t('Remove everything CalmWall made')),
        h('p', null, t('Deletes what CalmWall created in OPNsense. The LAN, the router login, the DNS server choice and rules added by hand stay. Devices on the deleted networks lose their network.')),
        list,
        liftChoice(p.traps, async (v) => { lift = v; plan = (await api(`leave/preview?lift=${v ? 1 : 0}`)).everything; draw(); }),
        h('div', { class: 'cw-form-actions' }, btn));
}
