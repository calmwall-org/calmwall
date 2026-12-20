/*
 * Firewall: access map (who can reach what) and exceptions;
 * desktop: a grid "from" x "to"; phone: one list per network
 */
import { h, word } from 'cw/dom.js';
import { t, tn } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { button, card, confirmDialog, icon, loading, notice, pageHeader, toggleRow } from 'cw/ui.js';
import { beforeAction, saveApply, trackUnsaved } from 'cw/unsaved.js';
import { planPanel } from 'cw/screens/network_form.js';
import { flash, highlightNext, refresh } from 'cw/flash.js';
import { openOpnsense } from 'cw/opnsense.js';
import { madeOutsideParts } from 'cw/payload.js';

const STATE_TEXT = {
    allowed: () => t('Allowed'),
    partial: () => t('Partly'),
    blocked: () => t('Blocked'),
    self: () => t('Inside'),
};

/** "seen 5 min ago" */
export function seenAgo(seen, now = Date.now() / 1000) {
    if (!seen) {
        return '';
    }
    const min = Math.max(0, Math.round((now - seen) / 60));
    if (min < 2) {
        return t('seen just now');
    }
    if (min < 60) {
        return t('seen %s min ago', min);
    }
    const hours = Math.round(min / 60);
    return hours < 48 ? t('seen %s h ago', hours) : t('seen %s days ago', Math.round(hours / 24));
}

/** a device label people can recognise: name, else the maker of the network card */
export function deviceLabel(d) {
    if (d.name) {
        return d.name;
    }
    if (d.vendor) {
        return t('%s device', d.vendor);
    }
    return d.random_mac ? t('Device with a private (random) MAC address') : t('Unknown device');
}

/** a one-step change: saved and applied in one request; not applied, nothing stays saved */
async function saveAndApply(path, body, okText) {
    if (!(await beforeAction())) {
        return {};
    }
    const r = await api(path, { ...body, apply: true });
    if (!r.apply) {
        return r;
    }
    flash(r.apply.status === 'ok' ? 'success' : 'error', r.apply.status === 'ok' ? okText
        : (r.apply.status_msg || r.apply.message || t('The change could not be applied.')));
    await refresh();
    return r;
}

/** "+ Add exception" (and the "one service" choice of a map cell) */
async function exceptionDialog(data, preset = {}) {
    const { networks, services, devices } = data;
    const form = { from_network: preset.from || networks[1]?.uuid || 'lan', to_network: preset.to || 'lan', from_device: '',
        to_device: '', service: preset.service || 'web', protocol: 'tcp', ports: '', note: '' };
    const errors = h('div', { class: 'cw-field-error' });
    const select = (options, value, onchange, attrs = {}) => {
        const s = h('select', { ...attrs, onchange: (e) => onchange(e.target.value) }, options.map(([v, label]) => h('option', { value: v }, label)));
        s.value = value;
        return s;
    };
    const netName = (uuid) => networks.find((n) => n.uuid === uuid)?.name || '';
    /** one line: [network] → [The whole network | One device…], then the devices seen there */
    const sidePicker = (side, label) => {
        const picked = (d) => {
            form[`${side}_device`] = d ? d.ip : '';
            form[`${side}_mac`] = d ? d.mac : '';
            form[`${side}_name`] = d ? d.name : '';
        };
        const list = h('div', { class: 'cw-device-pick', hidden: true });
        const scope = select([['network', t('The whole network')], ['device', t('One device…')]], 'network', () => draw(),
            { 'aria-label': t('%s: whole network or one device', label) });
        const draw = () => {
            picked(null);
            list.hidden = scope.value !== 'device';
            if (list.hidden) {
                list.replaceChildren();
                return;
            }
            const seen = devices.filter((d) => d.network === form[`${side}_network`]);
            const group = `cw-dev-${side}`;
            list.replaceChildren(h('div', { class: 'cw-device-pick-head' }, t('Devices seen in %s', netName(form[`${side}_network`]))),
                seen.length
                    ? h('div', { class: 'cw-device-list', role: 'radiogroup' }, seen.map((d) => h('label', { class: 'cw-device' },
                        h('input', { type: 'radio', name: group, onchange: () => picked(d) }),
                        h('span', { class: 'cw-device-text' },
                            h('span', { class: 'cw-device-name', dir: 'auto' }, deviceLabel(d)),
                            // the MAC too: a name is whatever the device announces (two can say "Dad's laptop")
                            h('span', { class: 'cw-device-meta' }, [d.ip, d.mac, seenAgo(d.seen)].filter(Boolean).join(' · '))))))
                    : h('p', { class: 'cw-muted cw-small' }, t('No devices seen in this network yet. A device shows up here after it got an address.')));
        };
        const net = select(netOptions, form[`${side}_network`], (v) => { form[`${side}_network`] = v; draw(); },
            { 'aria-label': t('%s network', label) });
        return h('div', { class: 'cw-field cw-side' },
            h('span', null, label),
            h('div', { class: 'cw-side-line' }, net, h('span', { class: 'cw-side-arrow', 'aria-hidden': 'true' }, '→'), scope),
            list);
    };
    const netOptions = networks.map((n) => [n.uuid, n.name]);
    const custom = h('div', { class: 'cw-grid-3', hidden: form.service !== 'custom' },
        h('label', { class: 'cw-field' }, h('span', null, t('Protocol')),
            select([['tcp', 'TCP'], ['udp', 'UDP'], ['tcp_udp', t('TCP and UDP')]], 'tcp', (v) => { form.protocol = v; })),
        h('label', { class: 'cw-field' }, h('span', null, t('Port or range')),
            h('input', { type: 'text', placeholder: '8080', oninput: (e) => { form.ports = e.target.value.trim(); } })));
    const body = h('div', { class: 'cw-exception-form' },
        sidePicker('from', t('From')),
        sidePicker('to', t('To')),
        h('label', { class: 'cw-field' }, h('span', null, t('What')),
            select(services.map((s) => [s.id, s.name]), form.service, (v) => { form.service = v; custom.hidden = v !== 'custom'; })),
        custom,
        h('p', { class: 'cw-muted cw-small' }, t('A device you pick keeps its address (a DHCP reservation is added).')),
        errors);
    // stays open until the server accepts it or the user cancels
    for (;;) {
        if (!(await confirmDialog(t('Add an exception'), body, t('Apply')))) {
            return;
        }
        const r = await saveAndApply('firewall/add_exception', {
            exception: { from_network: form.from_network, from_device: form.from_device, to_network: form.to_network,
                to_device: form.to_device, service: form.service, protocol: form.protocol, ports: form.ports, note: form.note },
            from_mac: form.from_mac || '', to_mac: form.to_mac || '', from_name: form.from_name || '', to_name: form.to_name || '',
        }, t('The exception was added.'));
        if (r.result === 'saved') {
            return;
        }
        errors.textContent = Object.values(r.validations || {}).join(' ') || r.message || t('Please check the fields.');
    }
}

async function deleteException(e) {
    const withDevice = e.from_device !== '' || e.to_device !== '';
    const keep = h('input', { type: 'checkbox', checked: true, id: 'cw-keep-res' });
    const body = h('div', null, h('p', null, e.text),
        withDevice ? h('label', { class: 'cw-check-inline', for: 'cw-keep-res' }, keep, t('Keep the address reservation of the device')) : null);
    if (await confirmDialog(t('Remove this exception?'), body, t('Remove'), 'danger')) {
        await saveAndApply('firewall/del_exception', { uuid: e.uuid, keep_reservation: !withDevice || keep.checked ? '1' : '0' },
            t('The exception was removed.'));
    }
}

/** click on a map cell between two networks */
async function cellEditor(data, row, col, cell) {
    const existing = data.exceptions.filter((e) => e.from_network === row.id && e.to_network === col.id);
    let choice = null;
    const options = [
        ['all', t('Allow everything from %s to %s', row.name, col.name)],
        ['one', t('Allow one service…')],
        ...(existing.length ? [['default', existing.length === 1 ? t('Back to the default (remove 1 exception)')
            : t('Back to the default (remove %d exceptions)', existing.length)]] : []),
    ];
    const radios = h('div', { class: 'cw-radio-group' }, options.map(([v, label]) => h('label', { class: 'cw-radio' },
        h('input', { type: 'radio', name: 'cw-cell', value: v, onchange: () => { choice = v; enable(true); } }), h('span', null, label))));
    let enable = () => {};
    const body = h('div', null, h('p', null, cell.text || STATE_TEXT[cell.state]()), radios);
    if (!(await confirmDialog(t('%s → %s', row.name, col.name), body, t('Continue'), 'primary', { gate: (set) => { enable = set; } }))) {
        return;
    }
    if (choice === 'all') {
        await saveAndApply('firewall/add_exception', { exception: { from_network: row.id, to_network: col.id, service: 'all' } },
            t('The exception was added.'));
    } else if (choice === 'one') {
        await exceptionDialog(data, { from: row.id, to: col.id });
    } else if (choice === 'default') {
        await saveAndApply('firewall/del_exception', { uuids: existing.map((e) => e.uuid), keep_reservation: '1' }, t('Back to the default.'));
    }
}

/**
 * colours by safety, not by allowed/blocked: as intended calm, less safe amber with ⚠, exceptions
 * their own colour, red only for a stop or paused internet; a legend, since phones show no hover
 */
function mapLegend() {
    const item = (safety, text) => h('span', { class: 'cw-legend-item' }, h('span', { class: `cw-legend-swatch is-${safety}`, 'aria-hidden': 'true' }), text);
    return h('p', { class: 'cw-map-legend' },
        item('intended', t('As intended')),
        item('less_safe', t('⚠ Less safe than its type')),
        item('exception', t('Exception (only what is listed)')),
        item('paused', t('Paused')),
        item('self', t('Inside (devices in one network talk directly; the router cannot block that)')));
}

/** the words of a cell: Allowed / Partly / Blocked / Paused, plus ⚠ when less safe */
function cellWords(cell) {
    const words = cell.safety === 'paused' ? t('Paused') : STATE_TEXT[cell.state]();
    return cell.safety === 'less_safe' || cell.drifted ? `⚠ ${words}` : words;
}

// the control on the network's page that explains its Internet cell
const INTERNET_TARGET = { allowed: 'pause', pause: 'pause', level: 'level', stop: 'top' };

/** a network's Internet cell opens its page at that control; the LAN has no page of its own */
function internetLink(row, cell, cls, ...content) {
    return h('a', {
        href: `#/networks/${encodeURIComponent(row.id)}`, class: cls,
        onclick: () => highlightNext(`network:${row.id}:${INTERNET_TARGET[cell.why] || 'top'}`),
    }, ...content);
}

function mapGrid(data, expert) {
    const { columns, rows } = data.map;
    const editable = (row, col) => !['internet', 'router'].includes(col.id) && row.id !== col.id;
    return h('div', { class: 'cw-map-scroll' }, h('table', { class: 'cw-map' },
        h('thead', null, h('tr', null, h('th', { scope: 'col' }, t('From ↓ / To →')), ...columns.map((c) => h('th', { scope: 'col' }, c.name)))),
        h('tbody', null, rows.map((row) => h('tr', null, h('th', { scope: 'row' }, row.name),
            ...columns.map((col) => {
                const cell = row.cells[col.id];
                const content = [h('span', { class: 'cw-map-state' }, cellWords(cell)),
                    cell.text && cell.state !== 'self' && cell.safety !== 'paused' ? h('span', { class: 'cw-map-text' }, cell.text) : null,
                    cell.note ? h('span', { class: 'cw-map-text cw-map-note' }, cell.note) : null,
                    expert && cell.rules.length ? h('ul', { class: 'cw-map-rules' }, cell.rules.map((r) => h('li', null, r.description))) : null];
                return h('td', { class: `cw-map-cell is-${word(cell.state)} is-${word(cell.safety || 'intended')}`, title: cell.state === 'self' ? cell.text : (cell.note || '') },
                    col.id === 'internet' && row.id !== 'lan'
                        ? internetLink(row, cell, 'cw-map-link', ...content, h('span', { class: 'cw-sr-only' }, t('Open the network %s', row.name)))
                        : editable(row, col)
                        ? h('button', {
                            type: 'button', class: 'cw-map-button', onclick: () => cellEditor(data, row, col, cell),
                            'aria-label': t('%s → %s: %s. Change', row.name, col.name, cell.note ? `${cellWords(cell)}, ${cell.note}` : cellWords(cell)),
                        }, ...content, h('span', { class: 'cw-map-edit', 'aria-hidden': 'true' }, icon('edit')))
                        : h('div', null, ...content));
            }))))));
}

/** phone: one list per network */
function mapList(data) {
    const { columns, rows } = data.map;
    const nameOf = Object.fromEntries(columns.map((c) => [c.id, c.name]));
    // the same safety marks as the grid: ⚠ and the note for less safe, the services for an exception
    const mark = (name, cell) => {
        let out = cell.state === 'partial' ? `${name} (${cell.text})` : name;
        if (cell.safety === 'less_safe' || cell.drifted) {
            out = `⚠ ${out} — ${cell.note}`;
        }
        return out;
    };
    const words = (ids, cells) => ids.map((id) => mark(nameOf[id], cells[id]));
    return h('ul', { class: 'cw-map-list' }, rows.map((row) => {
        const reach = Object.keys(row.cells).filter((id) => id !== row.id && ['allowed', 'partial'].includes(row.cells[id].state));
        const from = rows.filter((r) => r.id !== row.id && ['allowed', 'partial'].includes(r.cells[row.id]?.state));
        return h('li', null, h('strong', null, row.name),
            h('p', null, t('Can reach: %s', reach.length ? words(reach, row.cells).join(', ') : t('nothing'))),
            h('p', null, t('Can be reached from: %s', from.length ? from.map((r) => mark(r.name, r.cells[row.id])).join(', ') : t('nobody'))),
            row.id !== 'lan' && row.cells.internet
                ? h('p', { class: row.cells.internet.safety === 'paused' ? 'cw-map-paused' : null }, internetLink(row, row.cells.internet, 'cw-link',
                    t('Internet: %s — open the network', row.cells.internet.text || cellWords(row.cells.internet))))
                : row.cells.internet?.safety === 'paused' ? h('p', { class: 'cw-map-paused' }, t('Internet: %s', row.cells.internet.text)) : null);
    }));
}

/** CalmWall's rules changed (a new version, an updated list): the bar applies them, leaving loses nothing */
function rulesUpdate() {
    trackUnsaved({ count: () => 1, quiet: true, order: 1, label: t('The firewall rules need an update'), discard: () => refresh(), apply: async () => {
        const r = await api('networks/apply', {});
        const message = r.status_msg || r.message || t('The change could not be applied.');
        return { ok: r.status === 'ok', done: !['busy', 'pending'].includes(r.status), message: r.status === 'ok' ? t('The firewall rules are up to date.') : message };
    } });
    return notice('info', h('strong', null, t('The firewall rules need an update')), ' ',
        t('CalmWall has newer firewall rules for your networks. Apply puts them in place.'));
}

/** Force router DNS (switched on per network) and Strict: blocking DNS that goes around the router */
function forceDnsCard(dns) {
    const n = dns.force_dns_networks || 0;
    const form = { doh_strict: dns.doh_strict };
    const panel = planPanel();
    panel.message(t('No changes.'));
    const changed = () => form.doh_strict !== dns.doh_strict;
    let checked = false;
    const tracker = trackUnsaved({ count: () => (changed() ? 1 : 0), panel, order: 3, ready: () => checked,
        apply: () => saveApply('dns/set', { dns: { doh_strict: form.doh_strict } }, t('Force router DNS applied.')), discard: () => refresh() });
    const preview = async () => {
        checked = false;
        tracker.update();
        if (!changed()) {
            panel.message(t('No changes.'));
            return;
        }
        const p = await api('dns/preview', { dns: { doh_strict: form.doh_strict } });
        if (p.status !== 'ok') {
            panel.message(p.message || t('This cannot be saved.'));
            return;
        }
        panel.show({ steps: p.steps, notes: p.notes, actions: { doh_strict: form.doh_strict } });
        checked = true;
        tracker.update();
    };
    return card({ class: 'cw-form-section cw-force-dns-card' },
        h('h2', null, t('Force router DNS')),
        h('p', { class: 'cw-muted cw-small' }, t('In networks with "Force router DNS" (network page), devices can only use this router for DNS, and known encrypted DNS servers are blocked. Apple addresses and shared CDN addresses stay open, because normal websites use them.')),
        h('p', { class: 'cw-small' }, n === 0 ? t('No network uses it right now.') : n === 1 ? t('Used in 1 network.') : t('Used in %d networks.', n)),
        h('details', { class: 'cw-advanced', open: form.doh_strict || undefined },
            h('summary', null, t('Advanced')),
            toggleRow(t('Strict: also block DNS-over-HTTPS servers on shared CDN addresses'),
                t('Stops a few more ways around the DNS filter, but some normal websites on those addresses may not open.'),
                form.doh_strict, { onchange: (e) => { form.doh_strict = e.target.checked; preview(); } })),
        panel.el);
}

export async function render(el) {
    el.replaceChildren(loading());
    const [map, ex, dev, dns] = await Promise.all([api('firewall/map'), api('firewall/exceptions'), api('firewall/devices'), api('dns/get')]);
    const data = { map, exceptions: ex.exceptions, services: ex.services, networks: ex.networks, devices: dev.devices };
    let expert = false;
    const mapHolder = h('div');
    const drawMap = () => mapHolder.replaceChildren(h('div', { class: 'cw-map-desktop' }, mapGrid(data, expert)),
        h('div', { class: 'cw-map-phone' }, mapList(data)), mapLegend(),
        expert ? h('p', { class: 'cw-small' }, h('a', { href: '/ui/firewall/filter', class: 'cw-link',
            onclick: (e) => openOpnsense(e, '/ui/firewall/filter') }, t('Open the rules in OPNsense ↗'))) : '');
    drawMap();
    const expertSwitch = h('label', { class: 'cw-check-inline' },
        h('input', { type: 'checkbox', onchange: (e) => { expert = e.target.checked; drawMap(); } }), t('Show the OPNsense rules (expert)'));
    const addButton = button(t('+ Add exception'), { kind: 'primary', onclick: () => exceptionDialog(data) });
    const update = map.rules_update ? rulesUpdate() : null;

    el.replaceChildren(
        pageHeader(t('Firewall'), t('Who can reach what. Click a box to allow something; exceptions are listed below.')),
        update,
        card({ class: 'cw-form-section' }, h('div', { class: 'cw-card-head' }, h('h2', null, t('Access map')), expertSwitch),
            mapHolder),
        card({ class: 'cw-form-section' }, h('div', { class: 'cw-card-head' }, h('h2', null, t('Exceptions')), addButton),
            data.exceptions.length
                ? h('ul', { class: 'cw-exception-list' }, data.exceptions.map((e) => h('li', null,
                    h('span', null, h('strong', null, `${e.from_name} → ${e.to_name}`), ' · ', e.service_name),
                    button(t('Remove'), { kind: 'danger', onclick: () => deleteException(e) }))))
                : h('p', { class: 'cw-muted' }, t('No exceptions.'))),
        dns.status === 'ok' ? forceDnsCard(dns.dns) : null,
        card({ class: 'cw-form-section' }, h('h2', null, t('Access from the internet')),
            map.open_inbound.length
                ? [h('p', null, t('These let connections in from the internet. CalmWall does not change them; open full OPNsense to remove one.')),
                    h('ul', { class: 'cw-check-items' }, map.open_inbound.map((r) => h('li', null, r)))]
                : h('p', null, t('All incoming ports are closed. No port forwards.'))),
        ...(map.manual_rules.length || map.manual_aliases.length ? [h('details', { class: 'cw-check-more cw-muted cw-manual-note' },
            h('summary', null, t('Made outside CalmWall: %s. CalmWall doesn\'t change or manage them.', madeOutsideParts(map.manual_rules.length, map.manual_aliases.length, tn))),
            h('ul', { class: 'cw-check-items' }, [...map.manual_rules, ...map.manual_aliases].map((r) => h('li', null, r))),
            h('p', null, t('Need this in CalmWall? Write to hello@calmwall.org')))] : []),
        ...(data.networks.length < 2 ? [notice('info', t('Create a second network to see exceptions between networks.'))] : []));
}
