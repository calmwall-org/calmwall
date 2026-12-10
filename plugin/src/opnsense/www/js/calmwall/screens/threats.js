/*
 * Threat lists: a card on the Protection page. One switch per list
 * with what it blocks, its size and last check, the source page and the credit line. A switch
 * applies at once, with a toast and Undo (it cannot cut access to the router).
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { card, toggleRow } from 'cw/ui.js';
import { toast } from 'cw/toast.js';
import { instant } from 'cw/instant.js';

export async function threatCard() {
    const data = await api('threats/get');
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
        const stateClass = ['failing', 'stale', 'not_loaded', 'empty'].includes(l.state) ? 'cw-threat-line is-warn' : 'cw-threat-line';
        const row = toggleRow(l.name, l.what, !off.has(l.id), { onchange: (e) => setList(l.id, e.target.checked) });
        inputs[l.id] = row.querySelector('input');
        return h('div', { class: 'cw-threat-row', 'data-list': l.id },
            row,
            h('p', { class: `cw-small ${stateClass}` }, l.line, ' · ',
                h('a', { href: l.page, target: '_blank', rel: 'noopener noreferrer', class: 'cw-link' }, t('Source'))));
    });
    return h('div', { class: 'cw-threats' },
        card({ class: 'cw-form-section cw-threat-card' },
            h('h2', null, t('Threat lists')),
            h('p', { class: 'cw-muted cw-small' }, saved.lists.some((l) => !off.has(l.id))
                ? t('Devices in every network cannot connect to known dangerous addresses. Free lists, downloaded and refreshed by OPNsense itself.')
                : t('Every threat list is off: known dangerous addresses are not blocked.')),
            rows,
            h('p', { class: 'cw-muted cw-small cw-threat-credit' }, saved.credit)));
}
