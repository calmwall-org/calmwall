/*
 * restart and Shut down in the menu; the page says "done" only from the router's own facts: a newer
 * boot time after a restart, no answer at all after a shutdown
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { button, confirmDialog } from 'cw/ui.js';
import { flash, refresh } from 'cw/flash.js';
import { signedOut } from 'cw/signedout.js';

const EVERY = 3000;
const SLOW = 10 * 60 * 1000;
const MISSED_OFF = 3;
let updateRunning = false;

/** the two buttons under Emergency stop; disabled while an update runs */
export function powerButtons(stopActive) {
    const box = h('div', { class: 'cw-power' },
        button(t('Restart'), { class: 'cw-power-button', onclick: () => restart(stopActive) }),
        button(t('Shut down'), { class: 'cw-power-button', onclick: () => shutDown() }));
    setUpdateRunning(box, updateRunning);
    return box;
}

/** the update state can arrive before or after the buttons are drawn */
export function setUpdateRunning(within, running) {
    updateRunning = running;
    for (const b of within.querySelectorAll('.cw-power-button')) {
        b.disabled = running;
        b.title = running ? t('An update is running') : '';
    }
}

async function restart(stopActive) {
    const body = h('div', null,
        h('p', null, t('The internet stops for every network for about 2–5 minutes. This page comes back by itself.')),
        stopActive ? h('p', null, t('Emergency stop stays on after the restart.')) : null);
    if (await confirmDialog(t('Restart the router?'), body, t('Restart'))) {
        await ask('restart');
    }
}

async function shutDown() {
    const body = h('p', null, t('The internet stops until someone presses the router\'s power button. It cannot be turned on from here.'));
    if (await confirmDialog(t('Shut down the router?'), body, t('Shut down'), 'danger')) {
        await ask('shutdown');
    }
}

async function ask(action) {
    let r;
    try {
        r = await api(`power/${action}`, {});
    } catch (e) {
        flash('error', e.message);
        await refresh();
        return;
    }
    if (r?.status !== 'ok') {
        flash('error', r?.message || t('The router refused. Nothing was changed.'));
        await refresh();
        return;
    }
    follow(action, Number(r.booted) || 0, (Number(r.wait) || 90) * 1000);
}

/** one look at the router: 'old' (same boot), 'new' (a newer boot), 'login' (the restart ended the login), 'gone' */
async function look(booted) {
    const ctl = new AbortController();
    const timer = setTimeout(() => ctl.abort(), EVERY - 500);
    try {
        const r = await fetch('/api/calmwall/status', { credentials: 'same-origin', redirect: 'manual', signal: ctl.signal,
            headers: { Accept: 'application/json' } });
        // a restart ends every login: the login page answers instead of the API
        if (r.status === 401 || r.status === 403 || r.type === 'opaqueredirect') {
            return 'login';
        }
        if (!r.ok) {
            return 'gone';
        }
        const now = Number((await r.json())?.booted) || 0;
        return now > booted ? 'new' : 'old';
    } catch (e) {
        return 'gone';
    } finally {
        clearTimeout(timer);
    }
}

function follow(action, booted, wait) {
    const title = h('h2');
    const text = h('p', { 'aria-live': 'polite' });
    const actions = h('div', { class: 'cw-modal-actions' });
    const overlay = h('div', { class: 'cw-modal-overlay cw-power-overlay' },
        h('div', { class: 'cw-modal cw-power-wait', role: 'alertdialog', 'aria-label': t('Restart or shut down'), tabindex: '-1' }, title, text, actions));
    document.body.append(overlay);
    // the page behind cannot be reached while the box is open: Tab and screen readers stay in it
    const behind = [...document.body.children].filter((e) => e !== overlay);
    behind.forEach((e) => { e.inert = true; });
    const close = () => {
        behind.forEach((e) => { e.inert = false; });
        overlay.remove();
    };
    overlay.querySelector('.cw-power-wait').focus();
    const start = Date.now();
    let missed = 0;
    let open = true;
    let shown = '';
    const show = (head, line, closable = false) => {
        // drawn only when it changes, so a focused Close button keeps its focus
        if (shown === head + line) {
            return;
        }
        shown = head + line;
        title.textContent = head;
        text.textContent = line;
        actions.replaceChildren(...(closable ? [button(t('Close'), { onclick: () => { open = false; close(); refresh(); } })] : []));
    };
    const waiting = () => (action === 'restart'
        ? show(t('Restarting the router'), Date.now() - start >= SLOW
            ? t('This takes longer than usual. Check the router\'s power and cable.')
            : t('The router is restarting. Nothing to press — this page comes back by itself in 2–5 minutes.'))
        : show(t('Shutting down the router'), t('The router is shutting down…')));
    waiting();
    const tick = async () => {
        if (!open) {
            return;
        }
        const seen = await look(booted);
        if (!open) {
            return;
        }
        if (seen === 'new' || seen === 'login') {
            close();
            if (seen === 'login') {
                signedOut({ force: true, title: t('The router restarted'), returnTo: location.hash || '#/overview' });
            } else {
                window.location.reload();
            }
            return;
        }
        if (seen === 'gone') {
            missed += 1;
            if (action === 'shutdown' && missed >= MISSED_OFF) {
                show(t('The router no longer answers'), t('The router no longer answers: it is shutting down. When its lights go out it can be unplugged.'));
                return;
            }
            // also after "did not restart": the router went down after all
            waiting();
        } else {
            missed = 0;
            if (Date.now() - start >= wait) {
                show(action === 'restart' ? t('The router did not restart') : t('The router did not shut down'),
                    t('It still answers as before. Nothing was changed; you can try again.'), true);
            } else {
                waiting();
            }
        }
        setTimeout(tick, EVERY);
    };
    setTimeout(tick, EVERY);
}
