/*
 * "Who is online": the devices behind the Devices counts, from the same list (Engine\Online), so
 * "online" (active in the last 20 minutes) means the same here.
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { card, loading, notice, pageHeader } from 'cw/ui.js';

export async function render(el, params) {
    el.replaceChildren(loading());
    const one = params?.network || '';
    const r = await api(one ? `devices/online?network=${encodeURIComponent(one)}` : 'devices/online');
    if (r.status !== 'ok') {
        el.replaceChildren(h('a', { href: '#/devices', class: 'cw-back' }, t('← All networks')), notice('error', r.message || t('The list could not be loaded.')));
        return;
    }
    const devices = r.devices || [];
    const online = devices.filter((d) => d.online).length;
    const rows = devices.map((d) => h('tr', { class: d.online ? 'is-online' : 'is-seen', 'data-ip': d.ip },
        h('td', { class: d.name ? 'cw-device-name' : 'cw-muted', dir: 'auto' }, d.name || t('Unknown device')),
        h('td', { class: 'cw-num' }, d.ip),
        h('td', null, d.network === 'lan' || d.network === ''
            ? d.network_name : h('a', { href: `#/networks/${d.network}`, class: 'cw-link' }, d.network_name)),
        h('td', null, h('span', { class: `cw-online-dot ${d.online ? 'is-on' : ''}`, 'aria-hidden': 'true' }), ' ', d.seen_text)));
    el.replaceChildren(
        one ? h('a', { href: '#/devices', class: 'cw-back' }, t('← All networks')) : null,
        pageHeader(one ? t('Who is online in %s', r.network.name) : t('Who is online'),
            devices.length === 0 ? null
                : [devices.length === 1 ? t('1 device') : t('%s devices', devices.length), ' · ', t('%s online', online)]),
        card({ class: 'cw-devices' }, devices.length
            ? h('div', { class: 'cw-table-wrap' }, h('table', { class: 'cw-table cw-devices-table' },
                h('thead', null, h('tr', null, [t('Name'), t('Address'), t('Network'), t('Seen')].map((c) => h('th', { scope: 'col' }, c)))),
                h('tbody', null, rows)))
            : h('p', { class: 'cw-muted' }, t('No devices seen here in the last 20 minutes. A device shows up after it got an address or sent something.')),
        h('p', { class: 'cw-small cw-muted' },
            t('Online: active in the last 20 minutes. Devices with an address from the router are listed too. Names come from the devices themselves (DHCP) or from your reservations.'))));
}
