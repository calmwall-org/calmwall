/*
 * Health ("Check everything"): every check with ✓ / ⚠ / ✕ / i and one plain
 * line of what to do; the Overview traffic light links here; actions: Apply, Repair (with a
 * preview of what changes), Unblock (scan protection), open a network, open OPNsense
 */
import { h, word } from 'cw/dom.js';
import { t, tn } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { card, changeButton, confirmDialog, loading, notice, pageHeader } from 'cw/ui.js';
import { flash, refresh } from 'cw/flash.js';
import { flashApplied } from 'cw/ended.js';
import { openOpnsense } from 'cw/opnsense.js';
import { restoreInternet, setPaused } from 'cw/protection.js';
import { findDns } from 'cw/dnsfix.js';
import { isViewOnly } from 'cw/mode.js';
import { healthItems } from 'cw/health_items.js';

const MARK = { ok: '✓', warn: '!', fail: '✕', info: 'i' };

/** "1 thing to look at: Two-step login is off" / "…, and 2 more": the count with what it is */
export function attentionText(summary) {
    if (!summary.first) {
        return summary.text;
    }
    return summary.more ? t('%s: %s, and %s more', summary.text, summary.first, summary.more) : t('%s: %s', summary.text, summary.first);
}

/**
 * the Overview's status: something to look at stands alone in its colour, with what it is and a
 * link; the facts that hold stand in a calm strip of their own, never mixed into it
 */
export function statusStrips(summary, facts) {
    if (summary.level === 'good') {
        return h('div', { class: 'cw-status-strips' }, trafficLight(summary, { link: true, extra: facts }));
    }
    return h('div', { class: 'cw-status-strips' }, trafficLight({ ...summary, text: attentionText(summary) }, { link: true }),
        facts ? h('div', { class: 'cw-facts-strip' }, facts) : null);
}

/** the count on Health in the menu: set from the same answer as the bar, so the two never disagree */
export function healthBadge(summary) {
    const badge = document.querySelector('.cw-nav-badge');
    if (!badge || !summary) {
        return;
    }
    const n = Number(summary.count) || 0;
    badge.hidden = n === 0;
    // a screen reader hears the words, not a bare number
    badge.replaceChildren(...(n ? [h('span', { 'aria-hidden': 'true' }, String(n)),
        h('span', { class: 'cw-sr-only' }, tn('%s thing to look at', '%s things to look at', n))] : []));
    badge.className = `cw-nav-badge is-${word(summary.level)}`;
    badge.title = summary.text || '';
}

export function trafficLight(summary, { link = false, extra = '' } = {}) {
    const body = [h('span', { class: 'cw-light-dot', 'aria-hidden': 'true' }), h('span', { class: 'cw-light-text' }, summary.text),
        // Overview: "Internet 12 ms · 5 networks as intended · Active Protection on · last backup 15:26"
        extra ? h('span', { class: 'cw-light-extra' }, extra) : null];
    if (link) {
        body.push(h('span', { class: 'cw-light-link' }, t('Check everything →')));
        return h('a', { href: '#/health', class: `cw-light cw-light-${word(summary.level)}` }, ...body);
    }
    return h('div', { class: `cw-light cw-light-${word(summary.level)}`, role: 'status' }, ...body);
}

async function applyAll(button, path = 'networks/apply') {
    button.disabled = true;
    button.textContent = t('Applying…');
    try {
        flashApplied(await api(path, {}), t('Applied.'));
    } catch (e) {
        flash('error', e.message);
    }
    await refresh();
}

async function repair(button) {
    button.disabled = true;
    let preview;
    try {
        preview = await api('networks/repair_preview');
    } catch (e) {
        preview = { result: 'failed', message: e.message };
    }
    button.disabled = false;
    if (preview.result !== 'ok') {
        flash('error', preview.message || t('The repair could not be prepared.'));
        await refresh();
        return;
    }
    const body = h('div', null,
        h('p', null, t('CalmWall puts back its own rules and settings. What you created yourself is not touched.')),
        h('ol', { class: 'cw-plan-steps' }, preview.steps.map((s) => h('li', null, s))));
    if (!(await confirmDialog(t('Repair what CalmWall set?'), body, t('Repair')))) {
        return;
    }
    button.disabled = true;
    button.textContent = t('Repairing…');
    try {
        const r = await api('networks/repair', {});
        if (r.status === 'ok' || r.status === 'partial') {
            flashApplied(r, t('Repaired: CalmWall\'s own rules and settings are back.'));
        } else {
            flash('error', r.message || t('The repair did not finish.'));
        }
    } catch (e) {
        flash('error', e.message);
    }
    await refresh();
}

async function ipv6Off(button, label) {
    const body = h('div', null,
        h('p', null, t('Devices in this network then use IPv4 only, and the DNS filter covers them. Connections over IPv6 end.')),
        h('p', null, t('Undo brings IPv6 back.')));
    if (!(await confirmDialog(label, body, t('Turn IPv6 off')))) {
        return;
    }
    await applyAll(button, 'networks/ipv6_off');
}

async function unblock(button, ip) {
    button.disabled = true;
    try {
        const r = await api('health/unblock', { ip });
        flash(r.result === 'ok' ? 'success' : 'error', r.result === 'ok' ? t('Device %s was unblocked.', ip) : r.message);
    } catch (e) {
        flash('error', e.message);
    }
    await refresh();
}

const ACK_OFF = ['ids/ack_off', 'security/ack_off'];

function actionFor(check) {
    const a = check.action;
    if (!a) {
        return null;
    }
    switch (a.kind) {
        case 'ipv6_off': {
            // View only: the line and where it is in OPNsense, no button
            if (isViewOnly()) {
                return null;
            }
            const b = changeButton(a.label, { onclick: () => ipv6Off(b, a.label) });
            return b;
        }
        case 'repair': {
            const b = changeButton(a.label, { kind: 'primary', onclick: () => repair(b) });
            return b;
        }
        case 'unblock': {
            const b = changeButton(a.label, { onclick: () => unblock(b, a.ip) });
            return b;
        }
        case 'restore': {
            const b = changeButton(a.label, { kind: 'primary', onclick: () => { b.disabled = true; restoreInternet(); } });
            return b;
        }
        case 'resume': {
            const b = changeButton(a.label, { onclick: () => { b.disabled = true; setPaused(a.network, a.name || '', false); } });
            return b;
        }
        case 'ids_off': {
            // threat protection off: "Turn on" opens the page, "I understand, keep it off" says so
            const keep = changeButton(a.second.label, { onclick: async () => {
                keep.disabled = true;
                // only the two "keep it off" routes, whatever the answer names
                if (ACK_OFF.includes(a.second.path)) {
                    await api(a.second.path, { ack: '1' });
                }
                await refresh();
            } });
            return h('span', { class: 'cw-check-actions' }, h('a', { href: a.url, class: 'cw-btn cw-btn-primary' }, a.label), keep);
        }
        case 'dns_find':
        case 'dns_encrypt': {
            const b = changeButton(a.label, { kind: a.kind === 'dns_find' ? 'primary' : 'secondary', onclick: () => findDns(b, a.kind === 'dns_encrypt' ? 'dot' : '') });
            return b;
        }
        case 'open':
            return h('a', { href: `#/networks/${encodeURIComponent(a.network)}`, class: 'cw-btn cw-btn-secondary' }, a.label);
        case 'link':
            // a CalmWall page (#/...) opens here; an OPNsense page asks first
            return a.url.startsWith('#') ? h('a', { href: a.url, class: 'cw-btn cw-btn-secondary' }, a.label)
                : h('a', { href: a.url, class: 'cw-btn cw-btn-secondary', onclick: (e) => openOpnsense(e, a.url) }, a.label);
        default:
            return null;
    }
}

function checkItem(c) {
    const mark = h('span', { class: 'cw-check-mark', 'aria-label': { ok: t('OK'), warn: t('Look at this'), fail: t('Problem'), info: t('Note') }[c.status] },
        MARK[c.status]);
    if (c.status === 'info') {
        // calm and collapsed: rules added by hand are not a problem
        return h('li', { class: 'cw-check cw-check-info', 'data-check': c.id }, mark,
            h('details', { class: 'cw-check-text cw-check-more' },
                h('summary', null, h('span', { class: 'cw-check-title' }, c.title)),
                c.detail ? h('span', { class: 'cw-check-detail' }, c.detail) : null, where(c), itemList(healthItems(c))),
            h('span', { class: 'cw-check-action' }, actionFor(c)));
    }
    // a problem line stays short: its names one click away, so the person sees which rules to check
    const items = healthItems(c);
    return h('li', { class: `cw-check cw-check-${word(c.status)}`, 'data-check': c.id }, mark,
        h('span', { class: 'cw-check-text' }, h('span', { class: 'cw-check-title' }, c.title),
            c.detail ? h('span', { class: 'cw-check-detail' }, c.detail) : null, where(c),
            items ? h('details', { class: 'cw-check-more cw-check-items-more' },
                h('summary', null, t('Show the list (%d)', items.length)), itemList(items)) : null),
        h('span', { class: 'cw-check-action' }, actionFor(c)));
}

// names as text nodes, exactly as OPNsense stores them
const itemList = (items) => (items ? h('ul', { class: 'cw-check-items' }, items.map((x) => h('li', null, x))) : null);

// the place in OPNsense, in grey: the line itself names the network as Networks does
const where = (c) => (c.where ? h('span', { class: 'cw-check-where' }, c.where) : null);

export async function render(el) {
    el.replaceChildren(loading());
    const { summary, checks } = await api('health/checks');
    // problems first, notes (ⓘ) last
    const order = { fail: 0, warn: 1, ok: 2, info: 3 };
    const sorted = [...checks].sort((a, b) => order[a.status] - order[b.status]);
    healthBadge(summary);
    el.replaceChildren(
        pageHeader(t('Health'), t('Everything CalmWall checks on your router, problems first.')),
        trafficLight(summary),
        card({ class: 'cw-health' }, h('ul', { class: 'cw-health-list' }, sorted.map(checkItem))),
        ...(checks.length ? [] : [notice('info', t('No checks yet.'))]));
}
