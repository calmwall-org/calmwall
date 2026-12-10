/*
 * "Open full OPNsense ↗": a confirm first. Expert mode: changes to
 * CalmWall objects there are detected and shown on the Health screen. "Don't show again" is
 * remembered in this browser only (localStorage); the app works when storage is blocked.
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { confirmDialog } from 'cw/ui.js';
import { routerPath } from 'cw/url.js';

const KEY = 'calmwall.opnsense.noConfirm';

function remembered() {
    try {
        return window.localStorage.getItem(KEY) === '1';
    } catch (e) {
        return false;
    }
}

function remember() {
    try {
        window.localStorage.setItem(KEY, '1');
    } catch (e) {
        // storage blocked: ask again next time
    }
}

/** click handler for links into OPNsense; opens the URL in a new tab after the confirm */
export async function openOpnsense(event, url = '/') {
    event?.preventDefault();
    if (routerPath(url) === null) {
        return;
    }
    if (!remembered()) {
        const again = h('input', { type: 'checkbox', id: 'cw-opnsense-again' });
        const body = h('div', null,
            h('p', null, t('The full OPNsense interface is expert mode. You take responsibility for changes you make there.')),
            h('p', null, t('If you change objects CalmWall created, CalmWall notices it and shows it on the Health screen.')),
            h('label', { class: 'cw-check-inline', for: 'cw-opnsense-again' }, again, t("Don't show this again")));
        if (!(await confirmDialog(t('Open the full OPNsense?'), body, t('Open OPNsense')))) {
            return;
        }
        if (again.checked) {
            remember();
        }
    }
    window.open(url, '_blank', 'noopener');
}
