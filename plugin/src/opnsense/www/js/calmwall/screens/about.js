/*
 * About: the version, what CalmWall runs on and, in View only, that it only looks.
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { card, pageHeader } from 'cw/ui.js';
import { isViewOnly, viewOnlyLine } from 'cw/mode.js';

/** the attribution of the wizard's first screen and this page */
export function attribution() {
    const link = (href, text) => h('a', { href, target: '_blank', rel: 'noopener noreferrer', class: 'cw-link' }, text);
    return h('p', { class: 'cw-small cw-muted cw-attribution' },
        t('CalmWall runs on OPNsense®, the open-source firewall by Deciso B.V. (opnsense.org). OPNsense is not modified; CalmWall is an add-on that configures it. OPNsense is a trademark of Deciso B.V.; CalmWall is an independent project, not affiliated with or endorsed by Deciso.'), ' ',
        link('https://opnsense.org', 'opnsense.org'), ' · ', link('https://docs.opnsense.org', t('documentation')), ' · ',
        link('https://github.com/opnsense/core/blob/master/LICENSE', t('licence')));
}

export async function render(el) {
    const st = await api('status').catch(() => ({}));
    el.replaceChildren(
        pageHeader(t('About CalmWall'), st.version ? t('Version %s', st.version) : null),
        card({ class: 'cw-about' },
            h('p', null, isViewOnly() ? viewOnlyLine()
                : t('CalmWall sets up your home network on this router and keeps it safe. Everything it creates in OPNsense is marked "[CalmWall]".')),
            attribution()));
}
