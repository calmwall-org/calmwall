/*
 * View only: the router's networks and firewall rules as OPNsense has them. Read-only, no
 * interpretation: the rules are OPNsense's own table, in its order.
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { badge, card, loading, notice, pageHeader } from 'cw/ui.js';

const table = (head, rows, cls) => h('div', { class: 'cw-table-wrap' }, h('table', { class: `cw-table ${cls}` },
    h('thead', null, h('tr', null, head.map((c) => h('th', { scope: 'col' }, c)))), h('tbody', null, rows)));

export async function renderNetworks(el) {
    el.replaceChildren(loading());
    const r = await api('view/networks');
    if (r.status !== 'ok') {
        el.replaceChildren(notice('error', r.message || t('The networks could not be read.')));
        return;
    }
    const line = (label, value) => h('div', { class: 'cw-kv' }, h('span', { class: 'cw-muted' }, label), h('span', null, value));
    el.replaceChildren(
        pageHeader(t('Networks'), t('As they are set up in OPNsense')),
        h('div', { class: 'cw-view-networks' }, r.networks.map((n) => card({ class: 'cw-view-network', 'data-network': n.key },
            h('h2', null, n.name, ' ', badge(t('configured outside CalmWall'), 'grey')),
            line(t('Address'), n.subnets.join(', ') || t('none')),
            line(t('Router address'), n.gateway.join(', ') || t('none')),
            n.vlan ? line(t('VLAN'), t('tag %s on %s', n.vlan.tag, n.vlan.port)) : line(t('Port'), n.device),
            line(t('Addresses handed out'), n.dhcp.join(', ') || t('not by this router'))))),
        h('p', { class: 'cw-small cw-muted' }, t('Read from OPNsense; CalmWall does not change them.')));
}

export async function renderRules(el) {
    el.replaceChildren(loading());
    const r = await api('view/rules');
    if (r.status !== 'ok') {
        el.replaceChildren(notice('error', r.message || t('The firewall rules could not be read.')));
        return;
    }
    const head = [t('Order'), t('Interface'), t('Action'), t('Protocol'), t('Source'), t('Destination'), t('Port'), t('Description')];
    const row = (x) => h('tr', { class: x.enabled ? '' : 'is-disabled' },
        h('td', { class: 'cw-num' }, String(x.order)), h('td', null, x.interface),
        h('td', null, `${x.action}${x.direction === 'out' ? ` (${t('out')})` : ''}`), h('td', null, x.protocol || '*'),
        h('td', { dir: 'auto' }, x.source), h('td', { dir: 'auto' }, x.destination), h('td', null, x.port),
        h('td', { dir: 'auto' }, x.enabled ? x.description : [x.description, ' ', badge(t('off'), 'grey')]));
    const floating = r.rules.filter((x) => x.floating);
    const byInterface = new Map();
    for (const x of r.rules.filter((y) => !y.floating)) {
        byInterface.set(x.interface, [...(byInterface.get(x.interface) || []), x]);
    }
    el.replaceChildren(
        pageHeader(t('Firewall'), t('The rules as OPNsense has them, in its order')),
        floating.length ? card({ class: 'cw-view-rules' }, h('h2', null, t('Floating rules')), table(head, floating.map(row), 'cw-view-table')) : null,
        ...[...byInterface].map(([name, rules]) => card({ class: 'cw-view-rules' }, h('h2', null, name), table(head, rules.map(row), 'cw-view-table'))),
        card({ class: 'cw-view-forwards' }, h('h2', null, t('Port forwards')), r.forwards.length
            ? table([t('Interface'), t('Protocol'), t('Destination'), t('Forwarded to'), t('Description')], r.forwards.map((x) => h('tr', { class: x.enabled ? '' : 'is-disabled' },
                h('td', null, x.interface), h('td', null, x.protocol || '*'), h('td', null, x.destination), h('td', null, x.target),
                h('td', { dir: 'auto' }, x.description))), 'cw-view-table')
            : h('p', { class: 'cw-muted' }, t('None.'))),
        h('p', { class: 'cw-small cw-muted' }, t('Read from OPNsense; CalmWall does not change them.')));
}
