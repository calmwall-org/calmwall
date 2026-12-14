/*
 * Networks page: cards or list
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { button, card, linkButton, loading, lanCard, lanRow, networkCard, networkRow, networkRowHead, pageHeader } from 'cw/ui.js';
import { takeHighlight } from 'cw/flash.js';

const VIEW_KEY = 'calmwall.networks.view';

function savedView() {
    try {
        return window.localStorage.getItem(VIEW_KEY) === 'list' ? 'list' : 'cards';
    } catch (e) {
        return 'cards';
    }
}

function saveView(view) {
    try {
        window.localStorage.setItem(VIEW_KEY, view);
    } catch (e) {
        // storage blocked: the choice lasts until the page is reloaded
    }
}

/**
 * Networks: the full management view: cards or list (remembered per browser),
 * new network; after Create the new network is highlighted briefly
 */
const BUSY = ['pending', 'deleting'];
const EVERY = 5000;

export async function render(el) {
    el.replaceChildren(loading());
    let list = await api('networks/search');
    const highlight = takeHighlight('networks:');
    let view = savedView();
    const body = h('div');
    const toggle = h('div', { class: 'cw-segmented', role: 'group', 'aria-label': t('View') });
    const draw = () => {
        toggle.replaceChildren(...[['cards', t('Cards')], ['list', t('List')]].map(([id, label]) => h('button', {
            type: 'button', class: view === id ? 'is-selected' : '', 'aria-pressed': String(view === id),
            onclick: () => { view = id; saveView(id); draw(); },
        }, label)));
        const items = list.rows.map((net) => {
            const node = view === 'list' ? networkRow(net) : networkCard(net);
            if (net.uuid === highlight) {
                node.classList.add('is-highlighted');
            }
            return node;
        });
        // the LAN first, as in every list of networks
        const lan = list.lan ? (view === 'list' ? lanRow(list.lan) : lanCard(list.lan)) : null;
        body.replaceChildren(
            h('div', { class: view === 'list' ? 'cw-network-list' : 'cw-network-grid' }, view === 'list' ? [networkRowHead(), lan, ...items] : [lan, ...items]),
            list.rows.length ? null : card(null, h('p', null, t('No networks yet.')), linkButton(t('Create your first network'), '#/networks/new')));
    };
    draw();
    el.replaceChildren(
        pageHeader(t('Networks'),
            t('Separate networks in your home, each on its own VLAN. Devices in different networks are kept apart by CalmWall.'),
            linkButton(t('+ New network'), '#/networks/new')),
        ...(list.rows.length ? [h('div', { class: 'cw-toolbar' }, toggle,
            button(t('Print the VLAN card'), { onclick: () => vlanCard(list.rows) }))] : []),
        body);
    el.querySelector('.is-highlighted')?.scrollIntoView({ block: 'nearest' });
    // a change is applied on the router meanwhile: show "Applied" when it is, not "Pending" until
    // the page is reloaded; stops when the page is left
    const follow = async () => {
        if (!body.isConnected || !list.rows.some((n) => BUSY.includes(n.state))) {
            return;
        }
        try {
            const next = await api('networks/search');
            if (!body.isConnected) {
                return;
            }
            list = next;
            draw();
        } catch (e) {
            // the router is busy: try again
        }
        setTimeout(follow, EVERY);
    };
    setTimeout(follow, EVERY);
}

/** the card of the setup wizard: network -> number -> example, to enter in the switch / Wi-Fi */
function vlanCard(rows) {
    const example = (n) => ({ guests: t('New Wi-Fi name "Home-Guests" → %d', n.tag), iot: t('Wi-Fi "Home-Smart" → %d, or the switch port your TV is plugged into', n.tag),
        kids: t('Wi-Fi "Home-Kids" → %d', n.tag) })[n.template] || t('Wi-Fi or switch port → %d', n.tag);
    const overlay = h('div', { class: 'cw-modal-overlay' },
        h('div', { class: 'cw-modal cw-modal-wide', role: 'dialog', 'aria-modal': 'true', 'aria-label': t('VLAN card') },
            h('section', { class: 'cw-vlan-card' },
                h('div', { class: 'cw-vlan-card-head' }, h('h2', null, t('Enter these numbers in your switch or Wi-Fi access point')),
                    button(t('Print this card'), { onclick: () => window.print() })),
                h('table', { class: 'cw-table' },
                    h('thead', null, h('tr', null, [t('Network'), t('Number (VLAN)'), t('Example')].map((c) => h('th', { scope: 'col' }, c)))),
                    h('tbody', null, h('tr', null, h('td', null, t('Home')), h('td', null, t('none')), h('td', null, t('Your main Wi-Fi and cables, as they are now'))),
                        rows.filter((n) => n.state !== 'deleting').map((n) => h('tr', null, h('td', null, n.name), h('td', null, String(n.tag)), h('td', null, example(n))))))),
            h('div', { class: 'cw-modal-actions' }, button(t('Close'), { kind: 'primary', onclick: () => overlay.remove() }))));
    document.body.append(overlay);
}

