/*
 * "Checking the change…": opens in the click, because the router's pre-flight can take 10-15 s
 * before the confirm window or the Protection job's window takes over.
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';

let overlay = null;

/** open "Checking the change…" (a no-op while it is open) */
export function openApplying() {
    if (overlay) {
        return;
    }
    const step = (text, cls) => h('li', { class: `cw-progress-step ${cls}` }, h('span', { class: 'cw-progress-mark', 'aria-hidden': 'true' }), h('span', null, text));
    const box = h('div', { class: 'cw-modal cw-applying', role: 'alertdialog', 'aria-live': 'polite', 'aria-label': t('Applying the change') },
        h('h2', null, t('Applying the change')),
        h('ol', { class: 'cw-progress-steps' },
            step(t('Checking the change…'), 'is-current'),
            step(t('Changing the settings in OPNsense'), ''),
            step(t('Checking that you can still reach the router'), '')),
        h('p', { class: 'cw-small cw-muted' }, t('Keep this page open for a few seconds.')));
    // its own class: page navigation removes dialogs, never this one
    overlay = h('div', { class: 'cw-confirm-overlay cw-modal-overlay-keep cw-applying-overlay' }, box);
    document.body.append(overlay);
}

export function closeApplying() {
    overlay?.remove();
    overlay = null;
}

/** run a save-and-apply with the window open from the first moment; it is closed afterwards */
export async function withApplying(fn) {
    openApplying();
    try {
        return await fn();
    } finally {
        closeApplying();
    }
}
