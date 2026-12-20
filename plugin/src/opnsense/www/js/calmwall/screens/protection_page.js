/*
 * Protection: Active Protection, the router's load while it works, the threat lists and scan
 * protection per network
 */
import { h } from 'cw/dom.js';
import { t, tn } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { card, idsChoices, loading, notice, pageHeader } from 'cw/ui.js';
import { threatCard, threatLine, threatUpdater } from 'cw/screens/threats.js';
import { idsCard, statusLine } from 'cw/screens/ids.js';
import { advancedOnly, isSimple, simpleOnly } from 'cw/mode.js';
import { toast } from 'cw/toast.js';
import { instant } from 'cw/instant.js';
import { followQueued, runJob } from 'cw/ids_progress.js';
import { refresh } from 'cw/flash.js';
import { simpleIds } from 'cw/payload.js';
import { hourAxis, lineChart } from 'cw/charts.js';

/** CPU and memory of the last 24 hours (OPNsense's own RRD) */
export function loadCard(stats) {
    const r = stats?.router;
    if (!r) {
        return card({ class: 'cw-form-section cw-load-card' }, h('h2', null, t('Router load')),
            h('p', { class: 'cw-muted' }, t('The monitoring numbers could not be read.')));
    }
    const t1 = stats.now;
    const t0 = t1 - 86400;
    const pct = (v) => `${Math.round(v)} %`;
    const mem = r.memory.total_mb ? Math.round((100 * r.memory.used_mb) / r.memory.total_mb) : null;
    return card({ class: 'cw-form-section cw-load-card' },
        h('h2', null, t('Router load')),
        h('p', { class: 'cw-small cw-traffic-legend' },
            h('span', { class: 'cw-key is-cpu' }, r.cpu === null ? t('CPU —') : t('CPU %s % now', Math.round(r.cpu))), ' ',
            h('span', { class: 'cw-key is-mem' }, mem === null ? t('Memory —') : t('Memory %s % now', mem)),
            h('span', { class: 'cw-muted' }, ` · ${tn('%s core', '%s cores', r.cores)}`)),
        r.cpu_high ? notice('warn', t('CPU stays high — try a lower level of Active Protection, or "Internet connection only".')) : null,
        lineChart([{ points: r.cpu_day, kind: 'cpu' }, { points: r.memory_day, kind: 'mem' }],
            { t0, t1, height: 140, max: 100, unit: pct, axis: hourAxis(t0, t1), class: 'cw-load-chart',
                label: t('CPU and memory use over the last 24 hours, in percent') }));
}

/** which networks block a device that sweeps addresses or ports (set per network) */
function scanCard(rows) {
    const on = (n) => String(n.scan_protection) === '1';
    return card({ class: 'cw-form-section cw-scan-card' },
        h('h2', null, t('Scan protection')),
        h('p', { class: 'cw-muted cw-small' }, t('Blocks a device for 15 minutes when it sweeps addresses or ports. Set on each network page.')),
        rows.length ? h('ul', { class: 'cw-filter-list' }, rows.map((n) => h('li', null,
            h('a', { href: `#/networks/${n.uuid}`, class: 'cw-link' }, n.name),
            // the stored switch of a network not applied yet is not what the router does
            n.state && n.state !== 'applied' ? h('span', { class: 'cw-muted' }, t('Not applied yet'))
                : h('span', { class: on(n) ? 'cw-muted' : 'cw-filter-off' }, on(n) ? t('On') : t('Off')))))
            : h('p', { class: 'cw-muted' }, t('No networks yet.')));
}

/**
 * Simple mode: two switches that apply at once, the same settings as the Advanced cards (the
 * router-wide DNS filter level and Active Protection in its saved mode and place)
 */
async function simpleCard() {
    const [dns, ids] = await Promise.all([api('dns/get'), api('ids/get')]);
    if (dns.status !== 'ok' || ids.status !== 'ok') {
        return notice('error', t('The protection settings could not be loaded.'));
    }
    const filter = dns.dns.filter;
    // a level this card does not have is shown as not known, never as "Recommended"
    const ads = filter === 'malware' || filter === 'off' ? 'off' : ({ light: 'light', balanced: 'recommended', strict: 'strict' })[filter] || 'unknown';
    const s = ids.ids;
    // a level outside the three choices is named, never shown as one of them
    const idsStep = !s.enabled ? 'off' : ({ 1: 'basic', 3: 'recommended', 5: 'maximum' })[s.level] || 'unknown';
    const box = h('div', { class: 'cw-simple-protection' });
    const busy = () => box.querySelectorAll('button, input').forEach((b) => { b.disabled = true; });
    const setAds = async (v) => {
        busy();
        const level = ({ off: 'malware', light: 'light', recommended: 'balanced', strict: 'strict' })[v];
        const r = await instant('dns/set', { dns: { filter: level } }, () => (v === 'off'
            ? t('Ad blocking is off. Dangerous and fake sites are still blocked.')
            : t('Ad blocking: %s.', ({ light: t('Light'), recommended: t('Recommended'), strict: t('Strict') })[v])));
        if (!r.saved) {
            toast(r.message || t('Not saved.'), { kind: 'error' });
        }
        refresh();
    };
    const setIds = async (v) => {
        busy();
        if (v !== 'off') {
            // a job on the router; its window shows the result
            const lv = ({ basic: 1, recommended: 3, maximum: 5 })[v];
            const r = await runJob('ids/apply', { ids: { enabled: '1', level: lv, ...simpleIds(s) } });
            if (!r.ok) {
                toast(r.message, { kind: 'error' });
                refresh();
            }
            return;
        }
        const r = await api('ids/off', {});
        if (r.status === 'queued') {
            await followQueued(t('Turning off Active Protection'));
            return;
        }
        toast(r.message || t('Not saved.'), { kind: r.status === 'ok' ? 'success' : 'error' });
        refresh();
    };
    const part = (id, title, techName, line, value, steps, onpick) => {
        const on = value !== 'off';
        return h('section', { class: 'cw-setup-prot', 'data-part': id },
            h('div', { class: 'cw-setup-prot-head' }, h('div', null, h('h2', null, title, h('span', { class: 'cw-tech' }, ` (${techName})`)), h('p', { class: 'cw-muted' }, line)),
                h('label', { class: 'cw-switch' }, h('input', { type: 'checkbox', role: 'switch', checked: on, 'aria-label': title,
                    onchange: (e) => onpick(e.target.checked ? 'recommended' : 'off') }), h('span', { class: 'cw-switch-track', 'aria-hidden': 'true' }))),
            on ? h('div', { class: 'cw-segmented cw-setup-seg', role: 'group', 'aria-label': title },
                steps.map(([v, label]) => h('button', { type: 'button', 'aria-pressed': String(v === value), class: v === value ? 'is-active' : '',
                    onclick: () => { if (v !== value) { onpick(v); } } }, label))) : null);
    };
    box.append(
        part('ads', t('Block ads and trackers'), t('DNS filter'), t('Removes ads and stops companies from following you — on phones, TVs and computers.'), ads,
            [['light', t('Light')], ['recommended', t('Recommended')], ['strict', t('Strict')]], setAds),
        h('p', { class: 'cw-small cw-muted' }, filter === 'off' ? t('The DNS filter is off (set in Advanced): dangerous and fake sites are not blocked either.')
            : ads === 'unknown' ? t('The ad blocking level in use is not one of these three.')
                : t('Dangerous and fake sites are always blocked, even with ad blocking off.')),
        part('ids', t('Active Protection'), 'intrusion prevention · IDS/IPS · Suricata', t('Checks internet traffic for hacking attempts and infected devices calling home, and stops them.'), idsStep,
            idsChoices(s.recommend?.level), setIds),
        ...(idsStep === 'unknown' ? [h('p', { class: 'cw-small cw-muted' }, t('The level in use (Level %s) is not one of these three.', s.level))] : []),
        statusLine(s.status));
    return simpleOnly(card({ class: 'cw-form-section cw-simple-card' }, box));
}

export async function render(el) {
    el.replaceChildren(loading());
    // one answer and one updater for the card and Simple mode's line
    const threatGet = api('threats/get').catch(() => null);
    const updater = threatUpdater();
    const [ids, threats, statsRes, list, simple, threatData] = await Promise.all([idsCard(), threatGet.then((d) => threatCard(d, updater)),
        api('overview/stats').catch(() => null), api('networks/search'), isSimple() ? simpleCard() : null, threatGet]);
    el.replaceChildren(...[
        pageHeader(t('Protection'), isSimple()
            ? t('Two switches keep threats and ads out of your home. The details are in Advanced mode.')
            : t('What keeps threats out of your home: Active Protection checks the traffic, the threat lists block known bad addresses, scan protection stops devices that probe your networks.')),
        simple,
        isSimple() ? threatLine(threatData, updater) : null,
        advancedOnly(ids),
        advancedOnly(loadCard(statsRes && statsRes.status === 'ok' ? statsRes : null)),
        advancedOnly(threats),
        advancedOnly(scanCard(list.rows || []))].filter(Boolean));
}
