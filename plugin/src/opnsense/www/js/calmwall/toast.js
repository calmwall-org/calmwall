/*
 * A short message at the bottom of the window with an optional action ("Undo"), for changes that
 * apply at once. One at a time; a new one replaces the old one. It stays over
 * page changes and goes after a few seconds (not while the pointer or the keyboard is on it).
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';

const SHOW_MS = 8000;
let current = null;

/** opts: {kind: 'success'|'error'|'info', action: {label, onclick}} */
export function toast(text, opts = {}) {
    current?.remove();
    const kind = opts.kind || 'success';
    const close = h('button', { type: 'button', class: 'cw-toast-close', 'aria-label': t('Close'), onclick: () => el.remove() }, '✕');
    const action = opts.action ? h('button', { type: 'button', class: 'cw-toast-action', onclick: () => { el.remove(); opts.action.onclick(); } },
        opts.action.label) : null;
    const el = h('div', { class: `cw-toast is-${kind}`, role: kind === 'error' ? 'alert' : 'status' },
        h('span', { class: 'cw-toast-text' }, text), action, close);
    document.body.append(el);
    current = el;
    if (kind !== 'error' || opts.action) {
        let timer = setTimeout(() => el.remove(), SHOW_MS);
        const hold = () => clearTimeout(timer);
        const release = () => { clearTimeout(timer); timer = setTimeout(() => el.remove(), SHOW_MS / 2); };
        el.addEventListener('pointerenter', hold);
        el.addEventListener('pointerleave', release);
        el.addEventListener('focusin', hold);
        el.addEventListener('focusout', release);
    }
    return el;
}
