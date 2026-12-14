/*
 * threat lists: a card on the Protection page; one switch per list
 * with what it blocks, its size and last check, the source page and the credit line; a switch
 * applies at once, with a toast and Undo (it cannot cut access to the router). "Update lists now"
 * downloads them again; Simple mode shows only that button with one line
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { card, toggleRow } from 'cw/ui.js';
import { toast } from 'cw/toast.js';
import { instant } from 'cw/instant.js';
import { simpleOnly } from 'cw/mode.js';

// the router says when a press runs (until its lists were tried again, 5 min at most):
// the page asks often for 2 minutes, then calmly, and never offers a button the router would refuse
const FAST = 3000;
const SLOW = 15000;
const FAST_FOR = 120000;

const lineOf = (l) => h('p', { class: `cw-small ${['failing', 'stale', 'not_loaded', 'empty'].includes(l.state) ? 'cw-threat-line is-warn' : 'cw-threat-line'}` },
    l.line, ' · ', h('a', { href: l.page, target: '_blank', rel: 'noopener noreferrer', class: 'cw-link' }, t('Source')));

/**
 * "Update lists now" for one page: every place() gives a button and its notes, all moved together, so a
 * press in Simple mode's line also turns the hidden card's button off. redraw(threats) shows each new answer
 */
export function threatUpdater() {
    const places = [];
    let running = false;
    const busy = (on) => places.forEach(({ button }) => {
        button.disabled = on;
        button.textContent = on ? t('Updating…') : t('Update lists now');
    });
    const note = (make) => places.forEach(({ notes }) => notes.append(make()));
    let shown = false;
    const follow = async (since) => {
        running = true;
        const data = await api('threats/get').catch(() => null);
        // the page may not be drawn yet; it stops once it was there and is gone (another page)
        const here = places.some(({ button }) => button.isConnected);
        shown ||= here;
        if (!here && (shown || Date.now() - since > SLOW)) {
            running = false;
            return;
        }
        if (data?.status === 'ok') {
            places.forEach(({ redraw }) => redraw(data.threats));
        }
        if (data?.status === 'ok' && !data.threats.refreshing) {
            running = false;
            busy(false);
            places.forEach(({ notes }) => notes.querySelector('.cw-threat-still')?.remove());
            return;
        }
        const late = Date.now() - since >= FAST_FOR;
        if (late && !places[0]?.notes.querySelector('.cw-threat-still')) {
            note(() => h('p', { class: 'cw-small cw-muted cw-threat-still' }, t('Still updating. The lines change when the download arrives.')));
        }
        setTimeout(() => follow(since), late ? SLOW : FAST);
    };
    const press = async () => {
        busy(true);
        places.forEach(({ notes }) => notes.replaceChildren());
        const r = await api('threats/refresh', {}).catch((e) => ({ status: 'failed', message: e.message }));
        (r.skipped || []).forEach((x) => note(() => h('p', { class: 'cw-small cw-threat-skipped', 'data-list': x.id }, x.line)));
        if (r.status !== 'ok') {
            toast(r.message || t('The lists could not be updated now. Try again in a minute.'), { kind: 'error' });
        }
        if (!running) {
            follow(Date.now());
        }
    };
    return {
        place(redraw) {
            const p = { redraw, notes: h('div', { class: 'cw-threat-notes', 'aria-live': 'polite' }),
                button: h('button', { type: 'button', class: 'cw-btn cw-btn-secondary cw-threat-refresh cw-manage-only', onclick: press }, t('Update lists now')) };
            places.push(p);
            busy(running);
            return p;
        },
        resume(threats) {
            if (threats.refreshing && !running) {
                busy(true);
                follow(Date.now());
            }
        },
    };
}

/** Simple mode: "Threat lists: checked 2 hours ago · Update lists now" */
export function threatLine(data, updater = threatUpdater()) {
    if (data?.status !== 'ok' || !data.threats.summary) {
        return null;
    }
    const text = h('span', { class: 'cw-threat-summary' }, data.threats.summary);
    const u = updater.place((threats) => { text.textContent = threats.summary || ''; });
    updater.resume(data.threats);
    return simpleOnly(card({ class: 'cw-form-section cw-threat-simple' },
        h('p', { class: 'cw-small' }, text, ' · ', u.button), u.notes));
}

export async function threatCard(preloaded, updater = threatUpdater()) {
    const data = preloaded || await api('threats/get');
    if (data.status !== 'ok') {
        return card({ class: 'cw-form-section' }, h('h2', null, t('Threat lists')),
            h('p', { class: 'cw-muted' }, t('The threat lists could not be loaded.')));
    }
    const saved = data.threats;
    const off = new Set(saved.off);
    const inputs = {};

    // a switch applies at once: a threat list only blocks traffic out to known
    // bad addresses, it cannot cut access to the router; the toast offers Undo
    const setList = async (id, on) => {
        const want = new Set(off);
        if (on) {
            want.delete(id);
        } else {
            want.add(id);
        }
        Object.values(inputs).forEach((i) => { i.disabled = true; });
        const name = saved.lists.find((l) => l.id === id)?.name || id;
        const r = await instant('threats/set', { threats: { off: [...want] } },
            () => (on ? t('%s is on now.', name) : t('%s is off now.', name)), () => setList(id, !on));
        if (r.saved) {
            off.clear();
            want.forEach((x) => off.add(x));
        } else {
            toast(r.message || t('Not saved.'), { kind: 'error' });
        }
        Object.entries(inputs).forEach(([lid, i]) => { i.checked = !off.has(lid); i.disabled = false; });
    };

    const rows = saved.lists.map((l) => {
        const row = toggleRow(l.name, l.what, !off.has(l.id), { onchange: (e) => setList(l.id, e.target.checked) });
        inputs[l.id] = row.querySelector('input');
        return h('div', { class: 'cw-threat-row', 'data-list': l.id }, row, lineOf(l));
    });
    const u = updater.place((threats) => threats.lists.forEach((l) => {
        rows.find((r) => r.dataset.list === l.id)?.querySelector('.cw-threat-line')?.replaceWith(lineOf(l));
    }));
    updater.resume(saved);
    return h('div', { class: 'cw-threats' },
        card({ class: 'cw-form-section cw-threat-card' },
            h('h2', null, t('Threat lists')),
            h('p', { class: 'cw-muted cw-small' }, saved.lists.some((l) => !off.has(l.id))
                ? t('Devices in every network cannot connect to known dangerous addresses. Free lists, downloaded and refreshed by OPNsense itself.')
                : t('Every threat list is off: known dangerous addresses are not blocked.')),
            rows,
            saved.summary ? h('div', { class: 'cw-threat-actions' }, u.button, u.notes) : null,
            h('p', { class: 'cw-muted cw-small cw-threat-credit' }, saved.credit)));
}
