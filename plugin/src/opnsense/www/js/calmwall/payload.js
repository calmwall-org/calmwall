/*
 * network form state <-> CalmWall API payload; pure functions, no imports (unit-tested in Node)
 */

export const TOGGLES = [
    'block_to_other', 'block_from_other', 'block_from_trusted', 'block_admin',
    'block_ping', 'scan_protection', 'force_dns',
];

const BOOL = (v) => v === true || v === '1' || v === 1;

export function emptyForm() {
    const form = {
        name: '', template: 'iot', access_level: 'isolated', tag: '', subnet: '', prefix: '24', gateway: '',
        dhcp_enabled: true, dhcp_start: '', dhcp_end: '', dhcp_lease: '86400',
        search_domain: 'lan', ipv6_mode: 'off', dns_own: false, dns_filter: 'balanced', dns_allow: '', dns_block: '',
    };
    for (const toggle of TOGGLES) {
        form[toggle] = false;
    }
    return form;
}

/** API network (networks/info) -> form state */
export function fromNetwork(net) {
    const [subnet, prefix] = String(net.subnet || '').split('/');
    const form = emptyForm();
    for (const key of Object.keys(form)) {
        if (net[key] !== undefined && key !== 'subnet' && key !== 'prefix') {
            form[key] = typeof form[key] === 'boolean' ? BOOL(net[key]) : String(net[key]);
        }
    }
    form.subnet = subnet || '';
    form.prefix = prefix || '24';
    return form;
}

/** form state -> {"network": {...}} as the API expects it (strings, "1"/"0") */
export function toPayload(form) {
    const network = {
        name: form.name.trim(),
        template: form.template,
        access_level: form.access_level,
        tag: String(form.tag).trim(),
        subnet: form.subnet.trim() === '' ? '' : `${form.subnet.trim()}/${form.prefix}`,
        gateway: form.gateway.trim(),
        dhcp_enabled: form.dhcp_enabled ? '1' : '0',
        dhcp_start: form.dhcp_start.trim(),
        dhcp_end: form.dhcp_end.trim(),
        dhcp_lease: String(form.dhcp_lease),
        search_domain: form.search_domain.trim(),
        ipv6_mode: form.ipv6_mode,
        dns_own: form.dns_own ? '1' : '0',
        dns_filter: form.dns_filter,
        dns_allow: splitDomains(form.dns_allow).join('\n'),
        dns_block: splitDomains(form.dns_block).join('\n'),
    };
    for (const toggle of TOGGLES) {
        network[toggle] = form[toggle] ? '1' : '0';
    }
    return { network };
}

/** a template (templates/list) fills level and toggles; every other field stays */
export function applyTemplate(form, template) {
    const out = { ...form, template: template.id, access_level: template.access_level,
        dns_filter: template.dns_filter || form.dns_filter, dns_own: Boolean(template.dns_own) };
    for (const toggle of TOGGLES) {
        out[toggle] = Boolean(template.toggles[toggle]);
    }
    return out;
}

/** {"network.subnet": "msg"} -> {subnet: "msg"} (arrays joined) */
export function fieldErrors(validations) {
    const out = {};
    for (const [key, message] of Object.entries(validations || {})) {
        const field = key.replace(/^network\./, '');
        out[field] = Array.isArray(message) ? message.join(' ') : String(message);
    }
    return out;
}

/** true when two form states would save the same network */
export function sameNetwork(a, b) {
    return JSON.stringify(toPayload(a)) === JSON.stringify(toPayload(b));
}

/**
 * name for a new network from its template: "Smart home", or "Smart home 2", "Smart home 3" ...
 * when taken (case-insensitive, like the API); max 32 characters
 */
export function uniqueName(base, existing) {
    const taken = new Set((existing || []).map((n) => String(n).trim().toLowerCase()));
    const clean = String(base || 'Network').slice(0, 32).trim();
    if (!taken.has(clean.toLowerCase())) {
        return clean;
    }
    for (let i = 2; i < 1000; i++) {
        const suffix = ` ${i}`;
        const name = clean.slice(0, 32 - suffix.length).trim() + suffix;
        if (!taken.has(name.toLowerCase())) {
            return name;
        }
    }
    return clean;
}

/**
 * a name CalmWall gave (a template's network name, maybe with a number: "Guests 2"), not one
 * the user typed; decides whether a type change also renames by default
 */
export function isAutoName(name, templates) {
    const n = String(name || '').trim().toLowerCase();
    // "Media" is still on networks named before "/" was allowed in names
    const bases = [...(templates || []).map((tpl) => tpl.network_name), 'Media'];
    return bases.some((b) => {
        const base = String(b || '').trim().toLowerCase();
        return base !== '' && (n === base || (n.startsWith(`${base} `) && /^\d+$/.test(n.slice(base.length + 1))));
    });
}

/** delete confirm: the typed text equals the network name (case-insensitive, trimmed) */
export function nameMatches(typed, name) {
    return String(typed || '').trim().toLowerCase() === String(name || '').trim().toLowerCase() && String(name || '').trim() !== '';
}

/**
 * what each access level promises (same table as Engine\Templates::LEVEL_PROMISES);
 * a toggle that breaks the promise of the chosen level is shown honestly
 */
export const LEVEL_PROMISES = {
    trusted: { block_to_other: false, block_from_other: true, block_admin: false },
    isolated: { block_to_other: true, block_from_other: true, block_admin: true },
    offline: { block_to_other: true, block_from_other: true, block_admin: true },
};
const LEVEL_NAME = { trusted: (t) => t('Trusted'), isolated: (t) => t('Isolated'), offline: (t) => t('Offline') };
const CHANGE_TEXT = {
    block_to_other: (t, on) => (on ? t('cannot reach other networks') : t('can reach other networks')),
    block_from_other: (t, on) => (on ? t('not reachable from other networks') : t('reachable from all networks')),
    block_admin: (t, on) => (on ? t('cannot open the router admin page') : t('can open the router admin page')),
};

/** ["Isolated — changed: can reach other networks", ...], one per change; t = the translate function */
export function levelChangeLines(form, t) {
    const level = form.access_level || 'isolated';
    return Object.entries(LEVEL_PROMISES[level] || {})
        .filter(([toggle, expected]) => Boolean(form[toggle]) !== expected)
        .map(([toggle]) => t('%s — changed: %s', LEVEL_NAME[level](t), CHANGE_TEXT[toggle](t, Boolean(form[toggle]))));
}


/*
 * always allow / always block: domain names only, one per line when stored;
 * same rules as Engine\Filters::isDomain / listProblem
 */
const DOMAIN = /^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$/;

/** stored text -> list in stored order, unique; commas or spaces: data stored by older versions */
export function splitDomains(text) {
    const out = [];
    for (const d of String(text || '').toLowerCase().split(/[\s,;]+/)) {
        const clean = d.replace(/\.$/, '');
        if (clean && !out.includes(clean)) {
            out.push(clean);
        }
    }
    return out;
}

export function isDomain(d) {
    return d.length <= 253 && DOMAIN.test(d);
}

/** true when "parent" is d or one of d's parents */
export function covers(parent, d) {
    return d === parent || d.endsWith(`.${parent}`);
}

/**
 * the typed text for one list -> {domain} or {error}. own/other: the lists as they are now;
 * which: 'allow' | 'block'. t = the translate function
 */
export function checkDomain(typed, own, other, which, t) {
    const d = String(typed || '').trim().toLowerCase().replace(/\.$/, '');
    if (d === '') {
        return { error: t('Type a domain name, for example example.com.') };
    }
    if (!isDomain(d)) {
        return { error: t('Not a domain name. Enter a name like example.com (Latin letters, digits, hyphens and dots; no * or patterns).') };
    }
    if (own.includes(d)) {
        return { error: t('%s is already in the list.', d) };
    }
    const clash = other.find((o) => covers(o, d) || covers(d, o));
    if (clash !== undefined) {
        return { error: clash === d
            ? (which === 'allow' ? t('%s is in "Always block". Remove it there first.', d) : t('%s is in "Always allow". Remove it there first.', d))
            : t('%s and %s overlap: one is part of the other. Keep only one of them.', d, clash) };
    }
    return { domain: d };
}

/** a list entry covers the name itself and its subdomains: "example.com" covers "ads.example.com" */
function listCovers(list, domain) {
    const d = String(domain || '').toLowerCase();
    return (list || []).find((e) => d === e || d.endsWith(`.${e}`)) || null;
}

/**
 * "Check a domain" answers for the applied lists, so name a change on the page not applied yet;
 * pending/applied: {allow, block} or null; returns null or {kind: block|allow|unblock|unallow, entry}
 */
export function unappliedListChange(domain, pending, applied) {
    if (!pending || !applied) {
        return null;
    }
    for (const [list, added, removed] of [['block', 'block', 'unblock'], ['allow', 'allow', 'unallow']]) {
        const now = listCovers(pending[list], domain);
        const before = listCovers(applied[list], domain);
        if (now && !before) {
            return { kind: added, entry: now };
        }
        if (before && !now) {
            return { kind: removed, entry: before };
        }
    }
    return null;
}

/** a save that starts blocking: the running mode is Off, Only warn me or the watchdog's fallback */
export function startsBlocking(saved, form) {
    const blocking = BOOL(saved?.enabled) && saved?.mode === 'block' && !BOOL(saved?.fallback);
    return BOOL(form?.enabled) && form?.mode === 'block' && !blocking;
}

/** what the Simple card sends: from Off only Only warn me, as Block needs its dialog */
export function simpleIds(saved) {
    return { mode: BOOL(saved?.enabled) && saved?.mode === 'block' ? 'block' : 'alert', where: saved?.where || 'home' };
}

/** "2 rules, 1 alias": only the parts above 0 */
export function madeOutsideParts(rules, aliases, tn) {
    return [rules > 0 ? tn('%d rule', '%d rules', rules) : null, aliases > 0 ? tn('%d alias', '%d aliases', aliases) : null]
        .filter(Boolean).join(', ');
}

/**
 * how many changes a page holds (the "N changes not applied yet" bar): one per changed
 * field; a list counts each added or removed entry
 */
export function countChanges(form, saved, keys, listKeys = []) {
    const toList = (v) => (Array.isArray(v) ? v.map((x) => String(x).toLowerCase()) : splitDomains(v));
    let n = 0;
    for (const k of keys) {
        if (listKeys.includes(k)) {
            const a = new Set(toList(form?.[k]));
            const b = new Set(toList(saved?.[k]));
            n += [...a].filter((x) => !b.has(x)).length + [...b].filter((x) => !a.has(x)).length;
        } else if (String(form?.[k] ?? '') !== String(saved?.[k] ?? '')) {
            n += 1;
        }
    }
    return n;
}
