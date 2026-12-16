/*
 * DNS: encryption, DNSSEC and the DNS filter (Active Protection and threat lists are on Protection);
 * things are named by what they are: "Unbound DNS", never "CalmWall DNS"
 */
import { h, debounce, word } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { saveApply, trackUnsaved } from 'cw/unsaved.js';
import { countChanges } from 'cw/payload.js';
import { api } from 'cw/api.js';
import { button, card, confirmDialog, icon, loading, notice, pageHeader, toggleRow } from 'cw/ui.js';
import { unappliedListChange } from 'cw/payload.js';
import { flash, refresh } from 'cw/flash.js';
import { countLine, followCount, levelOptionText, planPanel } from 'cw/screens/network_form.js';
import { domainLists } from 'cw/domain_lists.js';
import { changeList, instant } from 'cw/instant.js';
import { advancedOnly, isSimple } from 'cw/mode.js';
import { findDns } from 'cw/dnsfix.js';

const UPSTREAMS = [
    ['dot', () => t('Encrypted DNS via a provider (DNS over TLS) — recommended'),
        () => t('This router sends DNS questions encrypted to Cloudflare and/or Quad9. Your internet provider cannot read them; the DNS provider can.')],
    ['plain', () => t('The same providers, not encrypted'),
        () => t('For networks that block encrypted DNS. Your internet provider can read the names your devices look up.')],
    ['recursive', () => t('Router\'s own DNS (recursive)'),
        () => t('Private: asks the internet\'s root servers directly. Does not work in some networks.')],
];

/** "Website names": what is used now, a real lookup, and the fix in one button (Simple mode too) */
function statusCard(saved) {
    const line = h('p', { class: 'cw-dns-status-line cw-muted' }, t('Checking…'));
    const actions = h('div', { class: 'cw-form-actions' });
    api('dns/status').then((st) => {
        if (st.status !== 'ok') {
            line.textContent = t('This could not be checked.');
            return;
        }
        line.className = `cw-dns-status-line ${st.works ? 'cw-ok-line' : 'cw-toggle-warning'}`;
        line.textContent = st.line;
        const find = button(t('Find a DNS that works'), { kind: 'primary', onclick: () => findDns(find) });
        const encrypt = button(saved.choice === 'person' ? t('Use encrypted DNS') : t('Try encrypted again'), { onclick: () => findDns(encrypt, 'dot') });
        actions.replaceChildren(...[st.works ? null : find, st.mode === 'plain' ? encrypt : null].filter(Boolean));
    }).catch(() => { line.textContent = t('This could not be checked.'); });
    return card({ class: 'cw-form-section cw-dns-status' },
        h('h2', null, t('Website names')),
        h('p', null, t('Now: %s', saved.mode_title)),
        h('p', { class: 'cw-muted cw-small' }, t('All CalmWall networks use this router\'s DNS.')),
        line,
        saved.upstream === 'plain' && saved.choice !== 'person' ? h('p', { class: 'cw-muted cw-small' }, t('Your network blocked encrypted DNS when it was tested.')) : null,
        actions);
}

export async function render(el) {
    el.replaceChildren(loading());
    const data = await api('dns/get');
    if (data.status !== 'ok') {
        el.replaceChildren(notice('error', data.message || t('DNS settings could not be loaded.')));
        return;
    }
    const saved = data.dns;
    const form = { upstream: saved.upstream, cloudflare: saved.cloudflare, quad9: saved.quad9, dnssec: saved.dnssec,
        filter: saved.filter, allow: [...(saved.allow || [])], block: [...(saved.block || [])], lan_own: saved.lan_own,
        lan_filter: saved.lan_filter, lan_allow: [...(saved.lan_allow || [])], lan_block: [...(saved.lan_block || [])] };
    // sent as text, one per line, so an emptied list really clears
    const payload = () => ({ ...form, allow: form.allow.join('\n'), block: form.block.join('\n'),
        lan_allow: form.lan_allow.join('\n'), lan_block: form.lan_block.join('\n') });
    const panel = planPanel();
    // the domain lists apply at once: not part of the bar
    const KEYS = ['upstream', 'cloudflare', 'quad9', 'dnssec', 'filter', 'lan_own', 'lan_filter'];
    const changed = () => KEYS.some((k) => form[k] !== saved[k]);
    let checked = false;
    const tracker = trackUnsaved({ count: () => countChanges(form, saved, KEYS, []), panel, order: 2, ready: () => checked,
        apply: () => saveApply('dns/set', { dns: payload() }, t('DNS settings applied.')), discard: () => refresh() });
    const preview = debounce(async () => {
        checked = false;
        tracker.update();
        if (!changed()) {
            panel.message(t('No changes.'));
            return;
        }
        const p = await api('dns/preview', { dns: payload() });
        if (p.status !== 'ok') {
            panel.message(p.message || t('This cannot be saved.'));
            return; // the bar stays disabled: Cancel or change it
        }
        panel.show({ steps: p.steps, notes: p.notes, actions: payload() });
        checked = true;
        tracker.update();
    }, 300);

    const group = `cw-upstream-${Math.random().toString(36).slice(2, 8)}`;
    const radios = {};
    const providers = h('div', { class: 'cw-dns-providers' });
    const drawProviders = () => {
        providers.hidden = form.upstream === 'recursive';
        providers.replaceChildren(
            toggleRow('Cloudflare', t('1.1.1.1 and 1.0.0.1, checked as cloudflare-dns.com'), form.cloudflare,
                { onchange: (e) => { form.cloudflare = e.target.checked; drawProviders(); preview(); } }),
            toggleRow('Quad9', t('9.9.9.9 and 149.112.112.112, checked as dns.quad9.net; also blocks known malware domains'), form.quad9,
                { onchange: (e) => { form.quad9 = e.target.checked; drawProviders(); preview(); } }),
            h('p', { class: 'cw-muted cw-small' }, form.cloudflare && form.quad9
                ? t('Both (fastest answers, automatic failover): Unbound uses the fastest server and switches by itself when one does not answer.')
                : !form.cloudflare && !form.quad9 ? t('Choose at least one provider.') : ''));
    };
    const cards = h('fieldset', { class: 'cw-level-cards cw-upstream-cards' },
        h('legend', null, t('Where this router asks')),
        UPSTREAMS.map(([value, name, line]) => {
            radios[value] = h('input', { type: 'radio', name: group, value, checked: form.upstream === value,
                onchange: () => { form.upstream = value; drawCards(); drawProviders(); preview(); } });
            return h('label', { class: 'cw-level-card', 'data-upstream': value }, radios[value],
                h('span', { class: 'cw-level-card-text' }, h('span', { class: 'cw-level-card-name' }, name()),
                    h('span', { class: 'cw-level-card-line' }, line())));
        }));
    const drawCards = () => cards.querySelectorAll('.cw-level-card').forEach((c) =>
        c.classList.toggle('is-selected', c.dataset.upstream === form.upstream));
    drawCards();
    drawProviders();
    const dnssec = toggleRow(t('DNSSEC'), t('Checks that DNS answers really come from the owner of the name and were not changed on the way.'),
        form.dnssec, { onchange: (e) => { form.dnssec = e.target.checked; preview(); } });

    // DNS filter: router-wide settings for every network without its own; the LAN can
    // have its own here, every other network on its own page
    const choices = saved.filters || [];
    const info = saved.list_info || {};
    const levelSelect = (id, value, inUse, onchange) => {
        const sel = h('select', { id, onchange: (e) => onchange(e.target.value) },
            choices.map((f) => h('option', { value: f.id, disabled: Boolean(f.problem) && f.id !== value }, levelOptionText(f, f.name, inUse))));
        sel.value = value;
        return sel;
    };
    const levelName = (id) => choices.find((f) => f.id === id)?.name || id;
    const levelLists = (id, level) => {
        const d = h('details', { class: 'cw-level-lists', id });
        const draw = (lvl) => {
            const items = info.levels?.[lvl] || [];
            d.hidden = items.length === 0;
            d.replaceChildren(h('summary', null, t('What is in this level')),
                h('ul', null, items.map((l) => h('li', null, h('a', { href: l.url, target: '_blank', rel: 'noopener noreferrer', class: 'cw-link' }, l.name),
                    l.what ? ` — ${l.what}` : ''))),
                info.note ? h('p', { class: 'cw-muted cw-small' }, info.note) : null);
        };
        draw(level);
        return [d, draw];
    };
    const [wideLevelLists, drawWideLevelLists] = levelLists('cw-router-level-lists', form.filter);
    const [wideCount, drawWideCount] = countLine('cw-router-count', saved.filter_count, levelName(saved.filter), () => form.filter === saved.filter);
    const wideSelect = levelSelect('cw-router-filter', form.filter, saved.filter, (v) => { form.filter = v; drawWideLevelLists(v); drawWideCount(); preview(); });
    // add and ✕ save and apply at once; the toast offers Undo
    const commitTo = (list, keys) => (which, op, domain) => changeList({ list, which, op, domain }, (r) => {
        [saved[keys[0]], saved[keys[1]]] = [[...r.allow], [...r.block]];
        (list === 'router' ? wideLists : lanLists).setLists(r.allow, r.block);
    });
    const wideLists = domainLists({ name: t('every network on the router-wide settings'), scope: t('router-wide'), idPrefix: 'cw-router', allow: form.allow, block: form.block,
        savedAllow: saved.allow || [], savedBlock: saved.block || [], commit: commitTo('router', ['allow', 'block']),
        onChange: (allow, block) => { form.allow = allow; form.block = block; preview(); } });

    // the LAN: router-wide or its own (it has no network page)
    const [lanLevelLists, drawLanLevelLists] = levelLists('cw-lan-level-lists', form.lan_filter);
    const [lanCount, drawLanCount] = countLine('cw-lan-count', saved.lan_count, levelName(saved.lan_filter), () => form.lan_own && form.lan_filter === saved.lan_filter);
    const lanSelect = levelSelect('cw-lan-filter', form.lan_filter, saved.lan_own ? saved.lan_filter : null,
        (v) => { form.lan_filter = v; drawLanLevelLists(v); drawLanCount(); preview(); });
    const lanLists = domainLists({ name: t('the LAN'), scope: t('LAN only'), idPrefix: 'cw-lan', allow: form.lan_allow, block: form.lan_block,
        savedAllow: saved.lan_allow || [], savedBlock: saved.lan_block || [], commit: commitTo('lan', ['lan_allow', 'lan_block']),
        onChange: (allow, block) => { form.lan_allow = allow; form.lan_block = block; preview(); } });
    const lanOwnBody = h('div', { class: 'cw-own-filter', id: 'cw-lan-own' },
        h('div', { class: 'cw-field' }, h('label', { for: 'cw-lan-filter' }, t('LAN level')), lanSelect), lanCount, lanLevelLists, lanLists);
    followCount(wideCount, saved.count_pending, async () => {
        const next = await api('dns/get');
        drawWideCount(next.dns?.filter_count);
        drawLanCount(next.dns?.lan_count);
        return next.dns?.count_pending;
    });
    const lanSource = h('span', { class: 'cw-muted' });
    const drawLan = () => {
        drawLanCount();
        lanOwnBody.hidden = !form.lan_own;
        lanSource.textContent = form.lan_own ? t('Own: %s', choices.find((f) => f.id === form.lan_filter)?.name || form.lan_filter) : t('Router-wide');
    };
    drawLan();
    const lanToggle = toggleRow(t('Own DNS filter settings for the LAN'), t('Off: the LAN uses the router-wide settings above.'),
        form.lan_own, { onchange: (e) => { form.lan_own = e.target.checked; drawLan(); preview(); } });
    lanSelect.addEventListener('change', drawLan);
    // the LAN's own settings: opened from its row, in place, collapsed by default, so
    // the page shows one pair of Always allow / Always block unless the user asks for the LAN's
    const lanSection = h('li', { class: 'cw-lan-section', id: 'cw-lan-section', hidden: true },
        h('h3', null, t('LAN — its own settings (not router-wide)')), lanToggle, lanOwnBody);
    const lanEdit = h('button', { type: 'button', class: 'cw-link-button cw-lan-edit', 'aria-expanded': 'false', 'aria-controls': 'cw-lan-section',
        onclick: () => {
            lanSection.hidden = !lanSection.hidden;
            lanEdit.setAttribute('aria-expanded', String(!lanSection.hidden));
            lanEdit.textContent = lanSection.hidden ? t('Edit') : t('Close');
        } }, t('Edit'));

    const rows = (saved.networks || []).map((n) => h('li', { 'data-network': n.uuid },
        h('a', { href: `#/networks/${n.uuid}`, class: 'cw-link' }, n.name),
        h('span', { class: n.filter === 'off' ? 'cw-filter-off' : 'cw-muted' }, n.own ? n.source : t('Router-wide'),
            n.kids ? ` · ${t('plus adult sites and search engines without SafeSearch')}` : '',
            n.own && n.allow > 0 ? ` · ${t('%s always allowed', n.allow)}` : '',
            n.own && n.block > 0 ? ` · ${t('%s always blocked', n.block)}` : '')));
    const filterCard = card({ class: 'cw-form-section cw-filter-card' },
        h('h2', null, t('DNS filter')),
        h('p', { class: 'cw-muted cw-small' }, t('Blocks malware, phishing and, depending on the level, ads and trackers by name, with the free lists OPNsense downloads itself.')),
        h('h3', null, t('Router-wide settings')),
        h('p', { class: 'cw-muted cw-small' }, t('Every network without its own settings uses these. They share one copy of the lists in memory.')),
        h('div', { class: 'cw-field' }, h('label', { for: 'cw-router-filter' }, t('Level')), wideSelect),
        wideCount,
        wideLevelLists,
        wideLists,
        h('h3', null, t('Networks')),
        h('ul', { class: 'cw-filter-list' }, h('li', { 'data-network': 'lan' }, h('span', null, 'LAN'),
            h('span', null, lanSource, ' · ', lanEdit)), lanSection, ...rows),
        h('p', { class: 'cw-muted cw-small' }, t('Own settings for a network: on its network page, "Own DNS filter settings".')));

    // "Check a domain": OPNsense's own blocklist test, nothing is sent anywhere
    const checkInput = h('input', { type: 'text', id: 'cw-check-domain', placeholder: 'ads.example.com', autocomplete: 'off', spellcheck: 'false' });
    const checkNet = h('select', { id: 'cw-check-network' }, h('option', { value: 'lan' }, 'LAN'),
        ...(saved.networks || []).map((n) => h('option', { value: n.uuid }, n.name)));
    const checkResult = h('div', { class: 'cw-check-result', role: 'status' });
    // the lists a network uses, as edited on this page (form) or as applied (saved); null when its
    // lists are its own, on its network page
    const listsInUse = (network, src) => {
        if (network === 'lan') {
            return src.lan_own ? { allow: src.lan_allow || [], block: src.lan_block || [] } : { allow: src.allow || [], block: src.block || [] };
        }
        const n = (saved.networks || []).find((x) => x.uuid === network);
        return n && !n.own ? { allow: src.allow || [], block: src.block || [] } : null;
    };
    const runCheck = async () => {
        checkResult.replaceChildren(h('p', { class: 'cw-muted' }, t('Checking…')));
        let r;
        try {
            r = await api('dns/check', { domain: checkInput.value, network: checkNet.value });
        } catch (e) {
            r = { status: 'failed', message: e.message };
        }
        if (r.status !== 'ok') {
            checkResult.replaceChildren(notice('error', r.message || t('This could not be checked.')));
            return;
        }
        const allow = r.can_allow ? button(t('Always allow'), { onclick: async () => {
            if (!(await confirmDialog(t('Always allow %s?', r.domain), h('p', null, r.allow_where), t('Always allow'), 'primary'))) {
                return;
            }
            allow.disabled = true;
            const done = await instant('dns/allow', { domain: r.domain, network: checkNet.value }, (x) => x.line,
                (x) => changeList(x.undo, show));
            if (!done.saved) {
                checkResult.append(notice('error', done.message || t('Not saved.')));
                allow.disabled = false;
                return;
            }
            const a = done.answer;
            // applied at once, like any list entry; the list on this page follows
            const show = (x) => {
                if (a.undo.list === 'router' || a.undo.list === 'lan') {
                    const keys = a.undo.list === 'router' ? ['allow', 'block'] : ['lan_allow', 'lan_block'];
                    [saved[keys[0]], saved[keys[1]]] = [[...x.allow], [...x.block]];
                    (a.undo.list === 'router' ? wideLists : lanLists).setLists(x.allow, x.block);
                }
            };
            const keys = a.undo.list === 'router' ? ['allow', 'block'] : ['lan_allow', 'lan_block'];
            show({ allow: [...new Set([...(form[keys[0]] || []), r.domain])], block: form[keys[1]] || [] });
            checkResult.replaceChildren(h('p', { class: 'cw-check-line cw-check-allowed' }, h('strong', null, r.domain), ' — ', a.line));
        } }) : null;
        // the answer is for the applied lists; a change on this page not applied yet is said first
        const change = unappliedListChange(r.domain, listsInUse(checkNet.value, form), listsInUse(checkNet.value, saved));
        const lines = {
            block: () => t('%s is on your Always block list, not applied yet — Apply to block it.', r.domain),
            allow: () => t('%s is on your Always allow list, not applied yet — Apply to allow it.', r.domain),
            unblock: () => t('%s was taken off your Always block list, not applied yet — Apply to stop blocking it.', r.domain),
            unallow: () => t('%s was taken off your Always allow list, not applied yet — Apply to stop allowing it.', r.domain),
        };
        checkResult.replaceChildren(...[
            change ? h('p', { class: 'cw-toggle-warning cw-check-unapplied', role: 'status' }, icon('warn'), lines[change.kind]()) : null,
            h('p', { class: `cw-check-line cw-check-${word(r.result)}` }, h('strong', null, r.domain), ' — ', r.line),
            h('p', { class: 'cw-muted' }, r.why), change ? null : allow].filter(Boolean));
    };
    checkInput.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); runCheck(); } });
    const checkCard = card({ class: 'cw-form-section cw-check-card' },
        h('h2', null, t('Check a domain')),
        h('p', { class: 'cw-muted cw-small' }, t('Is a name blocked, and why? Also covers parent names: a block on example.com also blocks ads.example.com. Uses the lists as they are applied now; a change on this page that is not applied yet is said first.')),
        h('div', { class: 'cw-check-form' },
            h('div', { class: 'cw-field' }, h('label', { for: 'cw-check-domain' }, t('Domain')), checkInput),
            h('div', { class: 'cw-field' }, h('label', { for: 'cw-check-network' }, t('Network')), checkNet),
            button(t('Check'), { onclick: runCheck })),
        checkResult);

    // a firewall rule, so its card is on the Firewall page
    const forceLine = h('p', { class: 'cw-small cw-force-dns-moved' }, t('Force router DNS and Strict are on the Firewall page.'), ' ',
        h('a', { href: '#/firewall', class: 'cw-link' }, t('Open the Firewall page')));

    const notes = [];
    if (saved.forwarding) {
        notes.push(notice('info', t('In OPNsense, "Use system nameservers" is on for Unbound DNS. CalmWall does not change it; with it on, Unbound asks the nameservers of your internet provider first.')));
    }
    if (saved.other_forwarders > 0) {
        notes.push(h('p', { class: 'cw-muted cw-small' }, t('Forwarders set in OPNsense for single domains stay as they are (%s).', saved.other_forwarders)));
    }
    // Simple mode: "Check a domain" only; ad blocking is on the Protection page
    el.replaceChildren(
        pageHeader(t('DNS'), isSimple()
            ? t('Is a website blocked, and why? Ad blocking itself is on the Protection page.')
            : t('How this router answers DNS questions for all networks. Each network can also stop its devices from using other DNS servers (network page, "Force router DNS").')),
        statusCard(saved),
        advancedOnly(card({ class: 'cw-form-section cw-dns-card' },
            h('h2', null, t('Unbound DNS')),
            h('p', { class: 'cw-muted cw-small' }, t('Now: %s · DNSSEC %s', saved.upstream_text, saved.dnssec ? t('on') : t('off'))),
            cards, providers, dnssec, ...notes)),
        advancedOnly(filterCard),
        checkCard,
        advancedOnly(forceLine),
        advancedOnly(panel.el));
    panel.message(t('No changes.'));
}
