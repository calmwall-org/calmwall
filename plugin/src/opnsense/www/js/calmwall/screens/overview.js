/*
 * Overview; every number is read from OPNsense (overview/stats); unknown stays "—", never made up
 */
import { h, word } from 'cw/dom.js';
import { t, tn } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { findDns } from 'cw/dnsfix.js';
import { button, card, changeButton, confirmDialog, formatTime, justMovedNotice, linkButton, loading, notice, pageHeader, protectionChips, templateBadge } from 'cw/ui.js';
import { dismissOffer, isSimple, isViewOnly, mode, setMode, simpleOnly } from 'cw/mode.js';
import { flash, refresh } from 'cw/flash.js';
import { healthBadge, statusStrips, trafficLight } from 'cw/screens/health.js';
import { undoLastChange } from 'cw/screens/backups.js';
import { overviewNotices, updateProblem } from 'cw/screens/updates.js';
import { statusLine } from 'cw/screens/ids.js';
import { dayAxis, formatBytes, formatRate, hourAxis, lineChart, miniBars, sparkline } from 'cw/charts.js';
import * as live from 'cw/live.js';

/** seconds -> "12 days" / "5 hours" / "20 minutes" */
function formatDuration(s) {
    if (s >= 2 * 86400) {
        return t('%s days', Math.floor(s / 86400));
    }
    if (s >= 7200) {
        return t('%s hours', Math.floor(s / 3600));
    }
    return tn('%s minute', '%s minutes', Math.max(1, Math.floor(s / 60)));
}

const num = (n) => (n === null || n === undefined ? '—' : Number(n).toLocaleString());

function tone(info) {
    if (info.ok === false) {
        return 'is-bad';
    }
    if (info.warn) {
        return 'is-warn';
    }
    return info.set_up === false ? 'is-neutral' : '';
}

function statCard(id, label, title, titleClass, lines, extra) {
    return card({ class: 'cw-status-card', 'data-card': id },
        h('div', { class: 'cw-status-label' }, label),
        h('div', { class: `cw-status-title ${titleClass}` }, title),
        lines.filter(Boolean).map((l) => (l instanceof Node ? l : h('div', { class: 'cw-muted cw-small' }, l))),
        extra || null);
}

/** "12 ms · no loss · up 99.98 % this week" (only what OPNsense's gateway monitor measured) */
export function qualityLine(gw) {
    if (!gw || !gw.monitored) {
        return t('Connection quality is not measured yet');
    }
    const parts = [];
    if (gw.delay_ms !== null && gw.delay_ms !== undefined) {
        parts.push(t('%s ms', Math.round(gw.delay_ms)));
    }
    if (gw.loss_pct !== null && gw.loss_pct !== undefined) {
        parts.push(gw.loss_pct > 0 ? t('%s % loss', gw.loss_pct) : t('no loss'));
    }
    if (gw.up_week !== null && gw.up_week !== undefined) {
        parts.push(t('up %s % this week', gw.up_week));
    }
    return parts.join(' · ');
}

/** turn on OPNsense's gateway monitor: said plainly, then applied like every change */
async function measureQuality() {
    const ok = await confirmDialog(t('Measure the connection quality?'),
        t('OPNsense pings 1.1.1.1 (Cloudflare) every 5 seconds through your internet connection and shows the delay, the loss and how long the internet was up. This uses about 90 MB of data a month. You can turn it off again in OPNsense: System › Gateways.'),
        t('Measure'));
    if (!ok) {
        return;
    }
    const r = await api('settings/set', { settings: { gateway_monitor_ip: '1.1.1.1' }, apply: true });
    if (!r.apply) {
        flash('error', r.message || t('Not saved.'));
        return;
    }
    const applied = r.apply;
    // the router says "measured" only after it checked OPNsense's monitor
    if (applied.status === 'ok' && !applied.monitor_problem) {
        flash('success', t('The connection quality is measured from now on.'));
    } else {
        flash('error', applied.monitor_problem || applied.status_msg || applied.message || t('The change could not be applied.'));
    }
    await refresh();
}

/** the last check did not come back: nothing older is shown as true */
function notChecked(id, label, checked) {
    return statCard(id, label, t('Could not be checked since %s', formatTime(checked)), 'is-neutral',
        [t('The router did not answer the last check in time. The card shows the state again once it answers.')]);
}

function notCheckedLight(checked) {
    return h('div', { class: 'cw-status-strips' },
        trafficLight({ level: 'unknown', text: t('Could not be checked since %s', formatTime(checked)) }, { link: true }));
}

function internetCard(info, stats, checked, stale = false) {
    if (stale) {
        return notChecked('internet', t('Internet'), checked);
    }
    const inet = stats?.internet;
    const gw = inet?.gateway;
    const spark = gw?.day ? sparkline(gw.day, t('Latency over the last 24 hours')) : null;
    // both buttons change the router: shown disabled in View only
    const measure = inet && gw && !gw.monitored && gw.name
        // the data cost on its own small line: the button fits the card
        ? h('div', { class: 'cw-measure' },
            changeButton(t('Measure connection quality'), { class: 'cw-small-button', onclick: (e) => { e.target.disabled = true; measureQuality().finally(() => { e.target.disabled = false; }); } }),
            h('div', { class: 'cw-muted cw-tiny' }, t('about 90 MB a month')))
        : null;
    const fix = info.dns_fix ? changeButton(t('Find a DNS that works'), { kind: 'primary', class: 'cw-small-button', onclick: (e) => findDns(e.currentTarget) }) : null;
    return statCard('internet', t('Internet'), info.title, info.ok ? 'is-good' : tone(info), [
        info.names || null,
        // without the gateway monitor the reason for the title stands here
        inet && info.measured !== false ? qualityLine(gw) : info.detail,
        inet?.ip ? t('IP %s', inet.ip) : null,
        inet && inet.blocked_today !== null ? t('Blocked from the internet today: %s connections', num(inet.blocked_today)) : null,
        inet && inet.dns_today !== null ? t('DNS questions today: %s', num(inet.dns_today)) : null,
        spark, spark ? h('div', { class: 'cw-muted cw-tiny' }, t('Latency, last 24 h')) : null,
        // its words claim a recent check: say when that was
        checked ? h('div', { class: 'cw-muted cw-tiny cw-checked-at' }, t('Checked %s', formatTime(checked))) : null,
    ], fix || measure);
}

/** today's threats: blocked, or with Only warn me seen, the threat lists' blocks named apart */
function threatLines(threats, warnOnly) {
    if (!threats) {
        return [];
    }
    if (!warnOnly) {
        return [threats.total === 0 ? t('No threats blocked today') : tn('%s threat blocked today', '%s threats blocked today', threats.total, num(threats.total))];
    }
    const seen = threats.seen || 0;
    return [seen === 0 && threats.total === 0 ? t('No threats seen today') : null,
        seen > 0 ? tn('%s threat seen today (warning only)', '%s threats seen today (warning only)', seen, num(seen)) : null,
        threats.lists > 0 ? tn('%s blocked by the threat lists', '%s blocked by the threat lists', threats.lists, num(threats.lists)) : null];
}

function protectionCard(info, stats) {
    const warnOnly = stats?.threats_mode === 'alert';
    // with Only warn me little is blocked, so the bars count everything seen
    const week = (stats?.threats_week || []).map(([d, total, seen]) => [d, warnOnly && total !== null ? total + (seen || 0) : total]);
    const label = warnOnly ? t('Threats seen per day, last 7 days') : t('Threats blocked per day, last 7 days');
    return statCard('protection', t('Protection'), info.title, tone(info), [
        info.ids_status ? statusLine(info.ids_status) : null,
        info.detail,
        ...threatLines(stats?.threats_today, warnOnly),
        week.length ? h('div', { class: 'cw-week' }, miniBars(week, label), h('div', { class: 'cw-muted cw-tiny' }, label)) : null,
    ], h('a', { href: '#/protection', class: 'cw-link cw-small' }, t('Protection →')));
}

function dnsCard(info) {
    return statCard('dns', t('DNS'), info.title, tone(info), [info.detail],
        h('a', { href: '#/dns-settings', class: 'cw-link cw-small' }, t('DNS →')));
}

export function routerCard(stats) {
    const r = stats?.router;
    if (!r) {
        return statCard('router', t('Router'), '—', 'is-neutral', [t('The monitoring numbers could not be read.')]);
    }
    const memPct = r.memory.total_mb ? Math.round((100 * r.memory.used_mb) / r.memory.total_mb) : null;
    const gb = (mb) => (mb / 1024).toFixed(1);
    const hot = r.temperature !== null && r.temperature > 80;
    // one big value + one 24 h sparkline + short lines; the temperature only with a sensor
    return statCard('router', t('Router'), r.cpu === null ? '—' : t('CPU %s %', Math.round(r.cpu)), r.cpu_high || hot ? 'is-warn' : '', [
        sparkline(r.cpu_day || [], t('CPU over the last 24 hours'), 'cpu'),
        r.temperature !== null ? h('div', { class: `cw-small ${hot ? 'cw-temp-hot' : 'cw-muted'}` },
            hot ? t('%s °C · hot', Math.round(r.temperature)) : t('%s °C · normal', Math.round(r.temperature))) : null,
        t('Memory %s of %s GB', gb(r.memory.used_mb), gb(r.memory.total_mb)),
        memPct === null ? null : h('div', { class: 'cw-meter', role: 'meter', 'aria-valuemin': '0', 'aria-valuemax': '100',
            'aria-valuenow': String(memPct), 'aria-label': t('Memory used') },
        h('div', { class: `cw-meter-fill ${memPct > 85 ? 'is-warn' : ''}`, style: `width: ${memPct}%` })),
        [r.disk ? (r.disk.used_pct < 1 ? t('Disk under 1 % of %s GB', r.disk.total_gb) : t('Disk %s % of %s GB', r.disk.used_pct, r.disk.total_gb)) : null,
            stats.header?.boot ? t('up %s', formatDuration(stats.now - stats.header.boot)) : null].filter(Boolean).join(' · ') || null,
        r.devices ? h('a', { href: '#/devices', class: 'cw-link cw-devices-link' }, tn('%s device online', '%s devices online', r.devices, num(r.devices)))
            : t('%s devices online', num(r.devices)),
        stats.header?.opnsense ? h('div', { class: 'cw-muted cw-tiny cw-router-version' }, `OPNsense ${stats.header.opnsense}`) : null,
    ]);
}

/** "November 1": the router's calendar date, the same in every time zone of the browser */
export function routerDate(ymd) {
    const [y, m, d] = ymd.split('-').map(Number);
    return new Date(Date.UTC(y, m - 1, d)).toLocaleDateString(undefined, { day: 'numeric', month: 'long', timeZone: 'UTC' });
}

/** internet traffic: 24 hours / this month ("month starts on day N") */
function trafficCard(stats) {
    const tr = stats.traffic;
    let period = 'day';
    const body = h('div', { class: 'cw-traffic-body' });
    const b24 = h('button', { type: 'button', 'aria-pressed': 'true', 'data-period': 'day' }, t('24 hours'));
    const bMonth = h('button', { type: 'button', 'aria-pressed': 'false', 'data-period': 'month' }, t('This month'));
    const draw = () => {
        b24.setAttribute('aria-pressed', String(period === 'day'));
        bMonth.setAttribute('aria-pressed', String(period === 'month'));
        const rows = period === 'day' ? tr.day : tr.month;
        const [t0, t1] = period === 'day' ? [stats.now - 86400, stats.now] : [tr.month_start, stats.now];
        const [down, up] = period === 'day' ? tr.day_total : tr.month_total;
        const since = routerDate(tr.month_from);
        body.replaceChildren(
            h('p', { class: 'cw-small cw-traffic-legend' },
                h('span', { class: 'cw-key is-down' }, t('Download %s', formatBytes(down))), ' ',
                h('span', { class: 'cw-key is-up' }, t('Upload %s', formatBytes(up))), ' ',
                h('span', { class: 'cw-muted' }, period === 'day' ? t('· today since midnight')
                    : t('· this month (from %s, the month starts on day %s)', since, tr.month_day))),
            rows.some((r) => r[1] !== null)
                ? lineChart([{ points: rows.map((r) => [r[0], r[1]]), kind: 'down', fill: true }, { points: rows.map((r) => [r[0], r[2]]), kind: 'up' }],
                    { t0, t1, height: 180, axis: period === 'day' ? hourAxis(t0, t1) : dayAxis(t0, t1), class: 'cw-traffic-chart',
                        label: period === 'day' ? t('Internet traffic over the last 24 hours') : t('Internet traffic this month') })
                : h('p', { class: 'cw-muted' }, t('No traffic recorded yet.')),
            h('p', { class: 'cw-muted cw-tiny' }, t('Updates every 5 minutes')));
    };
    b24.addEventListener('click', () => { period = 'day'; draw(); });
    bMonth.addEventListener('click', () => { period = 'month'; draw(); });
    draw();
    return card({ class: 'cw-traffic-card' },
        h('div', { class: 'cw-card-head' }, h('h2', null, t('Internet traffic')),
            h('div', { class: 'cw-segmented', role: 'group', 'aria-label': t('Period') }, b24, bMonth)),
        body);
}

/** internet traffic right now: read while the page is open and visible, nothing stored */
function liveCard() {
    const now = h('p', { class: 'cw-small cw-live-now' }, t('Measuring…'));
    const chart = h('div', { class: 'cw-live-chart' });
    const el = card({ class: 'cw-live-card' }, h('div', { class: 'cw-live-head' }, h('h2', null, t('Internet right now')), now), chart,
        h('p', { class: 'cw-muted cw-tiny' }, t('The last minute, updated every second while this page is open')));
    let state = live.start();
    let delay = live.EVERY;
    const draw = (problem) => {
        now.replaceChildren(problem ? h('span', { class: 'cw-muted' }, problem)
            : state.now ? [h('span', { class: 'cw-key is-down' }, t('Download %s', formatRate(state.now[0]))), ' ',
                h('span', { class: 'cw-key is-up' }, t('Upload %s', formatRate(state.now[1])))]
                : t('Measuring…'));
        const t1 = state.points.length ? state.points.at(-1)[0] : 0;
        chart.replaceChildren(lineChart([{ points: state.points.map((p) => [p[0], p[1]]), kind: 'down', fill: true },
            { points: state.points.map((p) => [p[0], p[2]]), kind: 'up' }],
        { t0: t1 - (live.POINTS - 1) * (live.EVERY / 1000), t1, width: Math.max(300, chart.clientWidth || 600), height: 130, class: 'cw-live-svg', smooth: true, unit: (m) => formatRate(m),
            label: t('Internet traffic in the last minute') }));
        for (const row of document.querySelectorAll('.cw-pernet-card [data-network]')) {
            const v = state.networks[row.dataset.network];
            row.querySelector('.cw-pernet-now').textContent = v === undefined ? '' : t('now %s', formatRate(v));
        }
    };
    const tick = async () => {
        if (!el.isConnected) {
            return; // another page: stop
        }
        if (document.visibilityState !== 'visible') {
            document.addEventListener('visibilitychange', tick, { once: true }); // a hidden tab asks nothing
            return;
        }
        try {
            const r = await api('overview/live');
            if (r.status !== 'ok') {
                throw new Error(r.message);
            }
            state = live.step(state, r);
            delay = live.EVERY;
            draw(null);
        } catch (e) {
            if (e.status === 401 || e.status === 403) {
                return; // the session ended
            }
            // the router restarts or is busy: ask less often, never a storm of requests
            delay = live.backoff(delay);
            draw(e.message || t('The traffic counters could not be read.'));
        }
        if (el.isConnected) {
            setTimeout(tick, delay);
        }
    };
    draw(null);
    setTimeout(tick, 0);
    return el;
}

function perNetworkCard(stats) {
    const nets = stats.networks.filter((n) => n.bytes_today !== null).sort((a, b) => b.bytes_today - a.bytes_today);
    const max = Math.max(1, ...nets.map((n) => n.bytes_today));
    return card({ class: 'cw-pernet-card' }, h('h2', null, t('Traffic per network, today')), h('p', { class: 'cw-muted cw-tiny' }, t('Internet and between networks, both directions')),
        nets.length ? nets.map((n) => h('div', { class: 'cw-bar-row', 'data-network': n.uuid || 'lan' },
            h('div', { class: 'cw-bar-label' }, h('span', null, n.name, ' ', h('span', { class: 'cw-muted cw-tiny cw-pernet-now' })),
                h('span', { class: 'cw-muted' }, formatBytes(n.bytes_today))),
            h('div', { class: 'cw-bar' }, h('div', { class: 'cw-bar-fill', style: `width: ${Math.max(1, Math.round((100 * n.bytes_today) / max))}%` }))))
            : h('p', { class: 'cw-muted' }, t('No traffic recorded yet.')));
}

/** Simple mode: the warning before the advanced features */
export async function showAdvanced() {
    const ok = await confirmDialog(t('Advanced features'), h('div', null,
        h('p', null, t('These settings are for people who know networking. Wrong settings can make devices stop working. Undo and backups still protect you.'))),
        t('Show advanced features'), 'primary', { cancelText: t('Stay in simple mode') });
    if (ok && await setMode('advanced')) {
        refresh();
    }
}

/** existing installs: Simple mode is offered once */
function modeOffer() {
    if (mode().simple_offer !== 'show' || isSimple()) {
        return null;
    }
    const el = notice('info', h('strong', null, t('New: Simple mode')), ' — ',
        t('only the main things, in plain words. You can switch back any time.'), ' ',
        button(t('Try it'), { kind: 'primary', onclick: async () => { if (await setMode('simple')) { refresh(); } } }), ' ',
        button(t('No thanks'), { onclick: async () => { el.remove(); await dismissOffer(); } }));
    el.classList.add('cw-mode-offer');
    return el;
}

/** one small dot per network row, its meaning for screen readers and on hover */
function miniDot(net) {
    const [kind, label] = net.paused ? ['warn', t('Internet paused')]
        : ({ applied: ['ok', t('Applied')], pending: ['warn', t('Pending')], error: ['error', t('Needs attention')], deleting: ['neutral', t('Deleting')] })[net.state]
            || ['neutral', String(net.state)];
    return h('span', { class: `cw-mini-dot is-${kind}`, role: 'img', title: label, 'aria-label': label });
}

function networksTable(rows, stats, lanInfo) {
    const byUuid = Object.fromEntries((stats?.networks || []).map((n) => [n.uuid, n]));
    const lan = byUuid[''];
    // the count opens "Who is online" for that network
    const count = (devices, id) => (devices === null || devices === undefined ? '—'
        : devices > 0 ? h('a', { href: `#/devices/${id}`, class: 'cw-link', 'aria-label': tn('Who is online: %s device online', 'Who is online: %s devices online', devices) }, String(devices))
            : '0');
    const line = (name, link, vlan, access, filter, devices, dot, ids, type, id) => h('tr', null,
        h('td', null, dot, ' ', link ? h('a', { href: link, class: 'cw-link' }, name) : name, type ? [' ', type] : null),
        h('td', { class: 'cw-muted' }, vlan), h('td', { class: 'cw-muted' }, access),
        h('td', null, protectionChips(ids, filter)),
        h('td', { class: 'cw-muted cw-num' }, count(devices, id)));
    const body = [
        // the LAN is always the first row, also without the monitoring numbers
        line(t('LAN'), '#/dns-settings', '—', lanInfo?.access_summary || '', lan ? lan.filter : undefined, lan?.devices, miniDot({ state: 'applied' }), lan?.ids, null, 'lan'),
        ...rows.map((n) => line(n.name, `#/networks/${n.uuid}`, n.tag ? String(n.tag) : '—', n.access_summary,
            byUuid[n.uuid] ? byUuid[n.uuid].filter : undefined, byUuid[n.uuid]?.devices, miniDot(n), byUuid[n.uuid]?.ids,
            n.template_name ? templateBadge(n.template, n.template_name, n.template_changed) : null, n.uuid)),
    ];
    return card({ class: 'cw-networks-compact' },
        h('div', { class: 'cw-card-head' }, h('h2', null, t('Your networks')),
            h('a', { href: '#/networks', class: 'cw-link' }, t('Manage networks →'))),
        h('div', { class: 'cw-table-wrap' }, h('table', { class: 'cw-table cw-net-table' },
            h('thead', null, h('tr', null, [t('Network'), t('VLAN'), t('Access'), t('Protection'), t('Online')].map((c) => h('th', { scope: 'col' }, c)))),
            h('tbody', null, body))),
        rows.length ? null : h('p', null, t('No networks yet.'), ' ', h('a', { href: '#/networks/new', class: 'cw-link' }, t('Create your first network'))));
}

export function eventList(eventsList) {
    if (!eventsList.length) {
        return h('p', { class: 'cw-muted' }, t('No events yet. Changes, protection and update events will show up here.'));
    }
    return h('ul', { class: 'cw-event-list' }, eventsList.map((e) => h('li', { class: `cw-event cw-event-${word(e.severity)}` },
        h('span', { class: 'cw-event-message' }, e.message),
        h('span', { class: 'cw-event-time' }, formatTime(e.time)))));
}

function eventsCard(overview) {
    const last = overview.cards.last_change;
    return card({ class: 'cw-events-card' },
        h('div', { class: 'cw-card-head' }, h('h2', null, t('Recent events')), h('a', { href: '#/events', class: 'cw-link' }, t('All events →'))),
        last.undo ? h('div', { class: 'cw-undo-row' },
            h('span', null, t('Last change: %s · %s', last.detail, formatTime(last.time))),
            button(t('Undo'), { onclick: () => undoLastChange() }),
            h('a', { href: '#/backups', class: 'cw-link cw-small' }, t('Backups →'))) : null,
        eventList(overview.events));
}

export function headerLine(stats) {
    if (!stats) {
        return null;
    }
    const hd = stats.header;
    return [
        hd.calmwall ? `CalmWall ${hd.calmwall}` : null,
        // the same fact as Health and the Firewall page; without it, no claim either way
        !Array.isArray(hd.open_inbound) ? null
            : hd.open_inbound.length > 0
                ? tn('%s rule lets connections in from the internet (set in OPNsense)',
                    '%s rules let connections in from the internet (set in OPNsense)', hd.open_inbound.length)
                : t('nothing in your home is reachable from the internet'),
    ].filter(Boolean).join(' · ');
}

export function lightExtra(stats, overview) {
    const parts = [];
    const gw = stats?.internet?.gateway;
    if (gw?.monitored && gw.delay_ms !== null && gw.delay_ms !== undefined) {
        parts.push(t('Internet %s ms', Math.round(gw.delay_ms)));
    }
    const c = overview.counts;
    if (c.networks) {
        // "as intended" only for the networks no Health line names; the rest say "look at Health"
        parts.push(c.problems ? tn('%s of %s network with problems', '%s of %s networks with problems', c.networks, c.problems, c.networks)
            : c.intended === c.networks ? tn('%s network as intended', '%s networks as intended', c.networks)
                : c.intended === undefined ? null
                    : tn('%s of %s network as intended', '%s of %s networks as intended', c.networks, c.intended, c.networks));
    }
    const ids = overview.cards.protection.ids_status;
    if (ids) {
        parts.push(ids.tone === 'grey' ? t('Active Protection off') : ids.tone === 'green' ? t('Active Protection on') : ids.line);
    }
    const last = overview.cards.last_change;
    if (last.time) {
        parts.push(t('last backup %s', formatTime(last.time)));
    }
    return parts.join(' · ');
}

/** the bar and the menu's Health count from one answer; a missed check leaves the count as it was */
function strips(summary, facts) {
    healthBadge(summary);
    return statusStrips(summary, facts);
}

/** the status cards are asked again this often while the page is open and visible */
const RECHECK = 45000;

/**
 * keeps the status cards true while the page stays open; a missed check shows them as stale, never
 * the old state as true. parts: [element, make(overview, checked, stale)]; after: its own request
 */
function recheck(parts, overview, after = null) {
    const els = parts.map(([el]) => el);
    let last = overview;
    let at = Math.floor(Date.now() / 1000);
    const draw = (o, checked, stale) => parts.forEach(([, make], i) => {
        const next = make(o, checked, stale);
        els[i].replaceWith(next);
        els[i] = next;
    });
    const tick = async () => {
        if (!els[0].isConnected) {
            return; // another page: stop
        }
        if (document.visibilityState !== 'visible') {
            document.addEventListener('visibilitychange', tick, { once: true }); // a hidden tab asks nothing
            return;
        }
        try {
            const o = await api('overview/get', undefined, { timeout: RECHECK - 5000 });
            if (!o.cards) {
                throw new Error(o.message || 'no answer'); // busy or failed: not a check
            }
            if (els[0].isConnected) {
                last = o;
                at = Math.floor(Date.now() / 1000);
                draw(o, at, false);
                await after?.();
            }
        } catch (e) {
            if (e.status === 401 || e.status === 403) {
                return; // the session ended
            }
            // the router is busy, restarting or slow: not checked since the last answer; the next round asks again
            if (els[0].isConnected) {
                draw(last, at, true);
            }
        }
        if (els[0].isConnected) {
            setTimeout(tick, RECHECK);
        }
    };
    setTimeout(tick, RECHECK);
}

/** View only: what the router does now, nothing that changes it */
async function renderView(el) {
    const [overview, statsRes] = await Promise.all([api('overview/get'), api('overview/stats').catch(() => null)]);
    const stats = statsRes && statsRes.status === 'ok' ? statsRes : null;
    const c = overview.counts;
    const status = (o, at, stale) => h('div', { class: 'cw-overview-status' },
        stale ? notCheckedLight(at) : strips(o.health, c.networks ? tn('%s network', '%s networks', c.networks, c.networks) : ''),
        h('div', { class: 'cw-status-grid cw-two' }, internetCard(o.cards.internet, stats, at, stale), routerCard(stats)));
    const first = status(overview, Math.floor(Date.now() / 1000));
    recheck([[first, status]], overview);
    el.replaceChildren(
        pageHeader(t('Overview'), headerLine(stats)),
        first,
        liveCard(),
        stats ? h('div', { class: 'cw-row-2' }, trafficCard(stats), perNetworkCard(stats)) : null,
        card({ class: 'cw-events-card' },
            h('div', { class: 'cw-card-head' }, h('h2', null, t('Recent events')), h('a', { href: '#/events', class: 'cw-link' }, t('All events →'))),
            eventList(overview.events)));
}

export async function render(el) {
    el.replaceChildren(loading());
    if (isViewOnly()) {
        await renderView(el);
        return;
    }
    const [overview, list, updates, statsRes] = await Promise.all([api('overview/get'), api('networks/search'),
        api('updates/status').catch(() => null), api('overview/stats').catch(() => null)]);
    const stats = statsRes && statsRes.status === 'ok' ? statsRes : null;
    // traffic light = summary of the Health screen, with the short summary
    const lightOf = (o, at, stale) => (stale ? notCheckedLight(at) : strips(o.health, lightExtra(stats, o)));
    const gridOf = (o, at, stale) => h('div', { class: 'cw-status-grid cw-four' },
        internetCard(o.cards.internet, stats, at, stale),
        stale ? notChecked('protection', t('Protection'), at) : protectionCard(o.cards.protection, stats),
        stale ? notChecked('dns', t('DNS'), at) : dnsCard(o.cards.dns),
        routerCard(stats));
    const light = lightOf(overview);
    const grid = gridOf(overview, Math.floor(Date.now() / 1000));
    // the banner of an update with a problem comes and goes with the verdict, without a reload
    const bannerOf = (st) => updateProblem(st) || document.createComment('update banner');
    let banner = bannerOf(updates);
    recheck([[light, lightOf], [grid, gridOf]], overview, async () => {
        const st = await api('updates/status').catch(() => null);
        if (st?.status === 'ok' && banner.isConnected) {
            const next = bannerOf(st);
            banner.replaceWith(next);
            banner = next;
        }
    });
    let rows = list.rows;
    let table = networksTable(rows, stats, list.lan);

    el.replaceChildren(
        pageHeader(t('Overview'), headerLine(stats), h('div', { class: 'cw-header-actions' },
            simpleOnly(button(t('Advanced features'), { onclick: () => showAdvanced() })),
            linkButton(t('+ New network'), '#/networks/new'))),
        modeOffer(),
        overview.just_moved ? justMovedNotice() : null,
        light,
        banner,
        // one notice per update, never mixed
        ...overviewNotices(updates),
        grid,
        liveCard(),
        stats ? h('div', { class: 'cw-row-2' }, trafficCard(stats), perNetworkCard(stats)) : null,
        h('div', { class: 'cw-row-2 cw-row-wide' }, table, eventsCard(overview)));
    // "Pending" turns into "Applied" without a reload; stops when the page is left
    const follow = async () => {
        if (!table.isConnected || !rows.some((n) => ['pending', 'deleting'].includes(n.state))) {
            return;
        }
        try {
            const next = (await api('networks/search')).rows;
            if (!table.isConnected) {
                return;
            }
            rows = next;
            const fresh = networksTable(rows, stats, list.lan);
            table.replaceWith(fresh);
            table = fresh;
        } catch (e) {
            // the router is busy: try again
        }
        setTimeout(follow, 5000);
    };
    setTimeout(follow, 5000);
}
