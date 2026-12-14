/*
 * new network and network detail / edit: one form state (cw/payload.js) and one "What will be done"
 * panel, built from networks/preview (the planner that apply uses)
 */
import { h, debounce } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { autofill, changePrefix, hostCount, PREFIXES } from 'cw/addressing.js';
import { countChanges, applyTemplate, emptyForm, fieldErrors, fromNetwork, isAutoName, nameMatches, sameNetwork, splitDomains, toPayload, TOGGLES, uniqueName, levelChangeLines } from 'cw/payload.js';
import { domainLists } from 'cw/domain_lists.js';
import { trackUnsaved } from 'cw/unsaved.js';
import { changeList } from 'cw/instant.js';
import { advancedOnly, simpleOnly } from 'cw/mode.js';
import { button, card, confirmDialog, field, icon, loading, notice, pageHeader, protectionChips, stateBadge, templateBadge, toggleRow } from 'cw/ui.js';
import { flash, highlightNext, refresh, takeHighlight } from 'cw/flash.js';
import { pausedBanner, setPaused } from 'cw/protection.js';

const LEASES = [['3600', () => t('1 hour')], ['86400', () => t('1 day')], ['604800', () => t('7 days')]];

// one line per level on the radio cards
const LEVELS = [
    ['trusted', () => t('Trusted'), () => t('Internet, the router admin page and all your other networks.')],
    ['isolated', () => t('Isolated'), () => t('Internet only. Your Trusted networks can reach it; it cannot reach them.')],
    ['offline', () => t('Offline'), () => t('No internet. Only your Trusted networks can reach it. For cameras and devices that should never talk to the internet.')],
];

function toggleInfo() {
    return [
        ['block_to_other', t('Block access to other networks'), t('Devices here cannot reach your other networks.')],
        ['block_from_other', t('Block access from other networks'), t('Other networks cannot reach devices here. Exceptions come with the Firewall page.')],
        ['block_from_trusted', t('Also block your Trusted networks'), t('Even your own computers cannot reach devices here (fully isolated).')],
        ['block_admin', t('Block the router admin page'), t('DHCP and DNS still work.')],
        ['block_ping', t('Block ping to the router'), t("Devices cannot ping the router's address in this network.")],
        ['scan_protection', t('Scan protection'), t('Block a device that sweeps addresses or ports.')],
        ['force_dns', t('Force router DNS'), t("Devices cannot bypass the router's DNS, for example with 8.8.8.8 or encrypted DNS over TLS. DNS servers you set for this network stay allowed.")],
    ];
}

/** one plain line when a toggle is on the less safe side of its template */
const TOGGLE_WARNING = {
    block_to_other: () => t('Devices in this network will be able to reach your other networks.'),
    block_from_other: () => t('Your other networks will be able to reach devices in this network.'),
    block_from_trusted: () => t('Your Trusted networks will be able to reach devices in this network.'),
    block_admin: () => t('Devices in this network will be able to open the router admin page.'),
    block_ping: () => t('Devices in this network will be able to ping the router.'),
    scan_protection: () => t('A device that sweeps addresses or ports will not be blocked.'),
    force_dns: () => t("Devices will be able to use other DNS servers instead of the router's DNS."),
};
const LEVEL_RANK = { offline: 0, isolated: 1, trusted: 2 };
const LEVEL_ORDER = ['off', 'malware', 'light', 'balanced', 'strict'];

/**
 * builds the editable sections. ctx: {form, templates, base, filters, onChange, isNew, slug, suggestFor}
 * returns {sections: Node[], showErrors(errors), refreshSecurity()}
 */
function buildSections(ctx) {
    const inputs = {};
    const errorsEl = {};
    let previousTag = ctx.form.tag;
    // validation messages appear only for fields the user touched, or for all after Create
    // server errors after a save are always shown
    const touched = new Set();
    // fields the user typed into (a focus without typing does not count; an emptied field follows again)
    const typed = new Set();
    let suggestSeq = 0;
    let showAll = false;
    let lastErrors = {};
    const afterChange = [];

    const setValue = (name, value) => {
        ctx.form[name] = value;
        touched.add(name);
        afterChange.forEach((fn) => fn());
        ctx.onChange();
    };
    const text = (name, attrs) => {
        const input = h('input', {
            type: 'text', value: ctx.form[name], autocomplete: 'off', spellcheck: 'false', ...attrs,
            oninput: (e) => {
                if (e.target.value.trim() === '') {
                    typed.delete(name);
                } else {
                    typed.add(name);
                }
                setValue(name, e.target.value);
            },
            onblur: () => { touched.add(name); render(); },
        });
        inputs[name] = input;
        return input;
    };
    const labelled = (name, label, input, help) => {
        const f = field(label, input, help);
        errorsEl[name] = f.error;
        return f.wrap;
    };

    // 1. type: tiles on New network; on an existing network a badge + "Change type…", so the
    // network page does not look like the New network form
    const tiles = h('div', { class: 'cw-tiles', role: 'radiogroup', 'aria-label': t('Type of network') });
    const hint = h('div', { class: 'cw-template-hint' });
    const typeLine = h('div', { class: 'cw-type-line' });
    const visibleTemplates = () => ctx.templates.filter((tpl) => !tpl.hidden || tpl.id === ctx.form.template);
    const tileButton = (tpl, selected, onclick) => h('button', {
        type: 'button', role: 'radio', 'aria-checked': String(selected),
        class: `cw-tile ${selected ? 'is-selected' : ''} ${tpl.custom ? 'is-custom' : ''}`, onclick,
    }, h('span', { class: 'cw-tile-icon' }, icon(tpl.icon)), h('span', { class: 'cw-tile-name' }, tpl.name),
        h('span', { class: 'cw-tile-descr' }, tpl.description));
    const changeType = async () => {
        let chosen = null;
        const grid = h('div', { class: 'cw-tiles cw-tiles-dialog', role: 'radiogroup', 'aria-label': t('Type of network') });
        const note = h('p', { class: 'cw-muted' }, t('Choose the new type.'));
        // the name follows the type when CalmWall gave it ("Guests 2"), not when the user typed it
        // (otherwise the list looks as if nothing changed)
        const renameBox = h('input', { type: 'checkbox', checked: isAutoName(ctx.form.name, ctx.templates) });
        const renameText = h('span');
        const rename = h('label', { class: 'cw-rename', hidden: true }, renameBox, ' ', renameText);
        const newName = () => uniqueName(chosen.network_name || chosen.name,
            (ctx.existingNames || []).filter((n) => n.toLowerCase() !== ctx.form.name.trim().toLowerCase()));
        let enable = () => {};
        const draw = () => grid.replaceChildren(...visibleTemplates().map((tpl) => tileButton(tpl,
            (chosen?.id || ctx.form.template) === tpl.id, () => {
                chosen = tpl.id === ctx.form.template ? null : tpl;
                note.textContent = chosen
                    ? t('The network number (VLAN %s) and addresses stay the same — nothing to change in your switch or Wi-Fi. Only the rules change: %s (the %s defaults).',
                        ctx.form.tag, chosen.description, chosen.name)
                    : t('Choose the new type.');
                rename.hidden = !chosen || newName().toLowerCase() === ctx.form.name.trim().toLowerCase();
                if (chosen) {
                    renameText.textContent = t('Also rename to "%s"', newName());
                }
                enable(chosen !== null);
                draw();
            })));
        draw();
        const ok = await confirmDialog(t('Change the type of "%s"', ctx.form.name), h('div', null, grid, note, rename),
            t('Change type'), 'primary', { gate: (set) => { enable = set; } });
        if (ok && chosen) {
            if (!rename.hidden && renameBox.checked && inputs.name) {
                const name = newName();
                inputs.name.value = name;
                ctx.form.name = name;
            }
            Object.assign(ctx.form, applyTemplate(ctx.form, chosen));
            renderTiles();
            refreshSecurity();
            ctx.onChange();
        }
    };
    const renderTiles = () => {
        const current = ctx.templates.find((x) => x.id === ctx.form.template);
        const hints = current?.hint ? [notice('info', current.hint)] : [];
        if (ctx.form.template === 'guests') {
            // the router cannot separate devices inside one Wi-Fi
            hints.push(notice('info', t('Turn on "client isolation" for this Wi-Fi on your access point, so guests cannot reach each other. The router cannot do that for devices inside one network.')));
        }
        hint.replaceChildren(...hints);
        if (!ctx.isNew) {
            // a new type is only in the form until Apply: say so, the list still shows the
            // saved type
            const unsaved = ctx.saved && ctx.saved.template !== ctx.form.template;
            typeLine.replaceChildren(...[templateBadge(ctx.form.template, current?.name || ctx.form.template, differsFromTemplate()),
                unsaved ? h('span', { class: 'cw-muted cw-small cw-unsaved' }, t('Not applied yet: press Apply below.')) : null,
                h('button', { type: 'button', class: 'cw-link-button', onclick: changeType }, t('Change type…'))].filter(Boolean));
            return;
        }
        // hidden templates only show as the current one of a network
        tiles.replaceChildren(...visibleTemplates().map((tpl) => tileButton(tpl, ctx.form.template === tpl.id, async () => {
                if (tpl.id === ctx.form.template) {
                    return;
                }
                Object.assign(ctx.form, applyTemplate(ctx.form, tpl));
                // the name follows the type card until the user types their own
                if (!typed.has('name') && inputs.name) {
                    const name = uniqueName(tpl.network_name, ctx.existingNames || []);
                    inputs.name.value = name;
                    ctx.form.name = name;
                }
                renderTiles();
                refreshSecurity();
                ctx.onChange();
                // new network: each template suggests its own tag, the addresses follow, unless
                // the user typed a tag; existing networks never change tag or addresses
                if (ctx.isNew && ctx.suggestFor && !touched.has('tag')) {
                    const ask = ++suggestSeq;
                    let suggestion = null;
                    try {
                        suggestion = await ctx.suggestFor(tpl.id);
                    } catch (e) {
                        suggestion = null; // keep the current tag
                    }
                    if (ask === suggestSeq && !touched.has('tag') && suggestion?.tag) {
                        setTag(String(suggestion.tag));
                    }
                }
            })));
    };
    // defined below with the security section; used by the type badge
    let differsFromTemplate = () => false;

    // 2. network
    const showAddresses = (next) => {
        for (const name of ['subnet', 'prefix', 'gateway', 'dhcp_start', 'dhcp_end']) {
            if (inputs[name] && inputs[name].value !== next[name]) {
                inputs[name].value = next[name];
            }
        }
        Object.assign(ctx.form, next);
        afterChange.forEach((fn) => fn());
        ctx.onChange();
    };
    const tagInput = text('tag', { inputmode: 'numeric', maxlength: '4' });
    const setTag = (value) => {
        tagInput.value = value;
        const next = autofill(ctx.form, ctx.base, previousTag, value);
        previousTag = value;
        showAddresses(next);
    };
    tagInput.addEventListener('input', () => {
        touched.add('tag');
        setTag(tagInput.value);
    });
    const tagHelp = ctx.base
        ? t('A number from 2 to 4094. The addresses follow the tag (for tags up to 255).')
        : t('A number from 2 to 4094.');

    // 3. addresses and DNS
    const prefixSelect = h('select', { onchange: (e) => { touched.add('prefix'); showAddresses(changePrefix(ctx.form, e.target.value)); } },
        PREFIXES.map((p) => h('option', { value: String(p) }, t('/%d — %d addresses', p, hostCount(p)))));
    prefixSelect.value = ctx.form.prefix;
    inputs.prefix = prefixSelect;

    const dhcpFields = h('div', { class: 'cw-dhcp' });
    const dhcpSwitch = toggleRow(t('Give out addresses automatically (DHCP)'),
        t('Devices in this network get their address from this router.'), ctx.form.dhcp_enabled, {
            onchange: (e) => {
                setValue('dhcp_enabled', e.target.checked);
                dhcpFields.classList.toggle('is-disabled', !e.target.checked);
                for (const name of ['dhcp_start', 'dhcp_end', 'dns1', 'dns2', 'dns_router', 'dns_custom']) {
                    inputs[name].disabled = !e.target.checked;
                }
            },
        });
    // DNS for devices: named by what it is
    let dnsMode = ctx.form.dns1 || ctx.form.dns2 ? 'custom' : 'router';
    const routerText = h('span');
    const updateRouterText = () => {
        routerText.textContent = ctx.form.gateway
            ? t('This router (Unbound DNS, recommended): %s', ctx.form.gateway)
            : t('This router (Unbound DNS, recommended)');
    };
    afterChange.push(updateRouterText);
    updateRouterText();
    const customFields = h('div', { class: 'cw-grid-3' },
        labelled('dns1', t('DNS 1'), text('dns1', { placeholder: t('For example 9.9.9.9') })),
        labelled('dns2', t('DNS 2'), text('dns2', { placeholder: t('Optional') })));
    const dnsRadio = (value, label) => {
        const input = h('input', {
            type: 'radio', name: `cw-dns-${Math.random().toString(36).slice(2, 7)}`, value, checked: dnsMode === value,
            onchange: () => {
                dnsMode = value;
                customFields.hidden = value !== 'custom';
                if (value === 'router') {
                    for (const name of ['dns1', 'dns2']) {
                        inputs[name].value = '';
                        ctx.form[name] = '';
                    }
                    touched.delete('dns1');
                    touched.delete('dns2');
                    ctx.onChange();
                } else {
                    inputs.dns1.focus();
                }
            },
        });
        inputs[`dns_${value}`] = input;
        return h('label', { class: 'cw-radio' }, input, typeof label === 'string' ? h('span', null, label) : label);
    };
    const dnsGroup = h('div', { class: 'cw-radio-group', role: 'radiogroup', 'aria-label': t('DNS server for devices') },
        dnsRadio('router', routerText), dnsRadio('custom', t('Custom servers')));
    // one name for both radios of this form
    const groupName = inputs.dns_router.name;
    inputs.dns_custom.name = groupName;
    customFields.hidden = dnsMode !== 'custom';
    dhcpFields.append(
        h('div', { class: 'cw-grid-3' },
            labelled('dhcp_start', t('DHCP: first address'), text('dhcp_start')),
            labelled('dhcp_end', t('DHCP: last address'), text('dhcp_end'))),
        h('div', { class: 'cw-dns' }, h('span', { class: 'cw-dns-label' }, t('DNS server for devices')), dnsGroup,
            customFields));
    dhcpFields.classList.toggle('is-disabled', !ctx.form.dhcp_enabled);
    for (const name of ['dhcp_start', 'dhcp_end', 'dns1', 'dns2', 'dns_router', 'dns_custom']) {
        inputs[name].disabled = !ctx.form.dhcp_enabled;
    }

    const leaseSelect = h('select', { onchange: (e) => setValue('dhcp_lease', e.target.value) },
        LEASES.map(([value, label]) => h('option', { value }, label())));
    if (!LEASES.some(([v]) => v === String(ctx.form.dhcp_lease))) {
        leaseSelect.append(h('option', { value: String(ctx.form.dhcp_lease) }, t('%d seconds', ctx.form.dhcp_lease)));
    }
    leaseSelect.value = String(ctx.form.dhcp_lease);
    inputs.dhcp_lease = leaseSelect;

    const ipv6Select = h('select', { onchange: (e) => setValue('ipv6_mode', e.target.value) },
        h('option', { value: 'off' }, t('Off')),
        h('option', { value: 'track_wan', disabled: true }, t('Track WAN (later version)')));
    ipv6Select.value = ctx.form.ipv6_mode;
    inputs.ipv6_mode = ipv6Select;

    // DNS filter: levels, "Off" only under Advanced
    // "about N names", memory per level and the RAM guard come from the router (templates/list)
    const FILTERS = (ctx.filters || []).filter((f) => f.id !== 'off')
        .map((f) => [f.id, f.id === 'balanced' ? t('%s (recommended)', f.name) : f.name, f.line, f]);
    const savedFilter = ctx.form.dns_filter; // stays selectable even when it no longer fits
    const filterSelect = h('select', { id: 'cw-dns-filter', onchange: (e) => { setValue('dns_filter', e.target.value); refreshFilter(); } },
        FILTERS.map(([v, label, , f]) => h('option', { value: v, disabled: Boolean(f.problem) && v !== ctx.form.dns_filter },
            levelOptionText(f, label, ctx.inUse))));
    inputs.dns_filter = filterSelect;
    const filterLine = h('p', { class: 'cw-muted cw-small' });
    const kidsLine = h('p', { class: 'cw-muted cw-small', id: 'cw-kids-lists' });
    const filterWarning = h('div');
    const filterOff = h('input', { type: 'checkbox', id: 'cw-dns-filter-off', onchange: (e) => {
        setValue('dns_filter', e.target.checked ? 'off' : (templateOf()?.dns_filter || 'balanced'));
        refreshFilter();
    } });
    // Always allow | Always block: visible lists, applied with Apply
    const listName = () => ctx.form.name.trim() || t('this network');
    const lists = domainLists({
        name: listName(), scope: t('this network only'), idPrefix: 'cw-dns',
        allow: splitDomains(ctx.form.dns_allow), block: splitDomains(ctx.form.dns_block),
        savedAllow: splitDomains(ctx.saved?.dns_allow), savedBlock: splitDomains(ctx.saved?.dns_block),
        // an existing network: Add and ✕ apply at once; New network: with Create
        commit: ctx.uuid ? (which, op, domain) => changeList({ list: ctx.uuid, which, op, domain }, (r) => {
            ctx.saved.dns_allow = r.allow.join('\n');
            ctx.saved.dns_block = r.block.join('\n');
            lists.setLists(r.allow, r.block);
        }) : null,
        onChange: (allow, block) => {
            ctx.form.dns_block = block.join('\n');
            setValue('dns_allow', allow.join('\n'));
        },
    });
    const listsError = h('p', { class: 'cw-field-error', role: 'alert' });
    errorsEl.dns_allow = listsError;
    // "What is in this level": one line per list with its project page
    const levelLists = h('details', { class: 'cw-level-lists', id: 'cw-level-lists' });
    const listItem = (l) => h('li', null, h('a', { href: l.url, target: '_blank', rel: 'noopener noreferrer', class: 'cw-link' }, l.name),
        l.what ? ` — ${l.what}` : '');
    const drawLevelLists = (off, kids) => {
        const info = ctx.listInfo || {};
        const items = off ? [] : [...(info.levels?.[ctx.form.dns_filter] || [])];
        if (!off && ctx.form.force_dns) {
            for (const l of info.force_dns || []) {
                if (!items.some((x) => x.name === l.name)) {
                    items.push(l);
                }
            }
        }
        if (!off && kids) {
            items.push(...(info.kids || []));
        }
        levelLists.hidden = items.length === 0;
        const open = levelLists.open;
        levelLists.replaceChildren(h('summary', null, t('What is in this level')),
            h('ul', null, items.map(listItem)),
            info.note ? h('p', { class: 'cw-muted cw-small' }, info.note) : null);
        levelLists.open = open;
    };
    function refreshFilter() {
        // a type change sets the switch too (Kids: on)
        const ownInput = ownToggle?.querySelector('input');
        if (ownInput && ownInput.checked !== Boolean(ctx.form.dns_own)) {
            ownInput.checked = Boolean(ctx.form.dns_own);
            drawOwn();
        }
        const off = ctx.form.dns_filter === 'off';
        filterSelect.disabled = off;
        filterOff.checked = off;
        if (!off) {
            filterSelect.value = ctx.form.dns_filter || 'balanced';
        }
        const tpl = templateOf();
        // a Kids network also loads the Kids lists: its own RAM guard
        const kids = ctx.form.template === 'kids';
        const problem = (f) => (kids ? f.problem_kids : f.problem);
        for (const option of filterSelect.options) {
            const f = FILTERS.find(([v]) => v === option.value)?.[3];
            option.disabled = Boolean(f && problem(f)) && option.value !== savedFilter;
        }
        const chosen = FILTERS.find(([v]) => v === ctx.form.dns_filter);
        filterLine.textContent = off ? '' : ((chosen && problem(chosen[3])) || chosen?.[2] || '');
        drawCount();
        const extra = ctx.kidsExtra || {};
        kidsLine.textContent = kids && !off ? (extra.memory
            ? t('Kids also blocks adult sites and search engines without SafeSearch: %s more entries, about %s more memory.', Number(extra.entries).toLocaleString(), extra.memory)
            : t('Kids also blocks adult sites and search engines without SafeSearch.')) : '';
        drawLevelLists(off, kids);
        const name = listName();
        if (lists.dataset.name !== name) {
            lists.dataset.name = name;
            lists.setName(name);
        }
        const weaker = tpl && LEVEL_ORDER.indexOf(ctx.form.dns_filter) < LEVEL_ORDER.indexOf(tpl.dns_filter);
        filterWarning.replaceChildren(...(off
            ? [h('p', { class: 'cw-toggle-warning', role: 'status' }, icon('warn'),
                t('No DNS filter: malware and phishing sites are not blocked in this network. Health will show it.'))]
            : weaker ? [h('p', { class: 'cw-toggle-warning', role: 'status' }, icon('warn'),
                t('Less filtering than the %s type.', tpl.name))] : []));
    }
    // "Own DNS filter settings": off = the router-wide level and lists (DNS page)
    const wide = ctx.routerDns || { filter_name: t('Balanced'), allow: 0, block: 0 };
    const wideLine = h('p', { class: 'cw-muted cw-router-wide-line' },
        t('Uses the router-wide settings: %s', wide.filter_name),
        wide.allow > 0 ? ` · ${t('%s always allowed', wide.allow)}` : '',
        wide.block > 0 ? ` · ${t('%s always blocked', wide.block)}` : '',
        '. ', h('a', { href: '#/dns-settings', class: 'cw-link' }, t('Change them on the DNS page')));
    const ownCost = h('p', { class: 'cw-muted cw-small cw-own-cost' });
    const ownBody = h('div', { class: 'cw-own-filter' },
        labelled('dns_filter', t('Level'), filterSelect), filterLine, kidsLine, levelLists, filterWarning,
        lists, listsError,
        h('details', { class: 'cw-advanced' }, h('summary', null, t('Advanced')),
            h('label', { class: 'cw-check-inline', for: 'cw-dns-filter-off' }, filterOff, t('Turn the DNS filter off for this network'))));
    const ownToggle = toggleRow(t('Own DNS filter settings'),
        t('Off: this network uses the router-wide level and lists. On: its own level and lists; they cost extra memory.'),
        Boolean(ctx.form.dns_own), { onchange: (e) => { setValue('dns_own', e.target.checked); drawOwn(); } });
    // the network's level in use, its own or the router-wide one, until the user changes it
    const [count, drawCount] = countLine('cw-dns-count', ctx.dnsCount, FILTERS.find(([v]) => v === ctx.inUse)?.[3].name || '',
        () => Boolean(ctx.form.dns_own) === Boolean(ctx.saved?.dns_own) && (!ctx.form.dns_own || ctx.form.dns_filter === ctx.inUse));
    const drawOwn = () => {
        drawCount();
        ownBody.hidden = !ctx.form.dns_own;
        wideLine.hidden = Boolean(ctx.form.dns_own);
        if (!ctx.form.dns_own) {
            ownCost.textContent = '';
        }
    };
    drawOwn();
    const filterBlock = h('div', { class: 'cw-dns-filter' },
        h('h3', null, t('DNS filter')), ownToggle, ownCost, count, wideLine, ownBody);

    // 4. security: the template is only a starting point, every network's level and toggles
    // are editable; less safe than the template -> a plain warning
    const security = h('div', { class: 'cw-security' });
    const accessLine = h('p', { class: 'cw-access-line' });
    // radio cards, built once so keyboard focus survives a refresh
    const levelGroup = `cw-level-${Math.random().toString(36).slice(2, 8)}`;
    const levelRadios = {};
    const levelCards = h('fieldset', { class: 'cw-level-cards', id: 'cw-access-level', 'data-cw-target': 'level' },
        h('legend', null, t('Access level')),
        LEVELS.map(([level, name, line]) => {
            levelRadios[level] = h('input', {
                type: 'radio', name: levelGroup, value: level,
                onchange: () => { setValue('access_level', level); refreshSecurity(); },
            });
            return h('label', { class: 'cw-level-card', 'data-level': level },
                levelRadios[level],
                h('span', { class: 'cw-level-card-text' },
                    h('span', { class: 'cw-level-card-name' }, name()),
                    h('span', { class: 'cw-level-card-line' }, line())));
        }));
    const levelWarningSlot = h('div');
    const securityRest = h('div');
    security.replaceChildren(h('div', { class: 'cw-level' }, levelCards, levelWarningSlot), securityRest);
    const templateOf = () => ctx.templates.find((x) => x.id === ctx.form.template);
    const differs = (tpl) => tpl && !tpl.unknown && (tpl.access_level !== ctx.form.access_level ||
        TOGGLES.some((x) => Boolean(tpl.toggles?.[x]) !== Boolean(ctx.form[x])));
    function refreshSecurity() {
        const tpl = templateOf();
        for (const [level, radio] of Object.entries(levelRadios)) {
            radio.checked = level === ctx.form.access_level;
            radio.closest('label').classList.toggle('is-selected', radio.checked);
        }
        const levelWarning = tpl && !tpl.unknown && LEVEL_RANK[ctx.form.access_level] > LEVEL_RANK[tpl.access_level]
            ? h('p', { class: 'cw-toggle-warning', role: 'status' }, icon('warn'),
                t('This level gives more access than the %s template.', tpl.name))
            : null;
        const rows = toggleInfo()
            .filter(([toggle]) => toggle !== 'block_from_trusted' || ctx.form.access_level !== 'trusted')
            .map(([toggle, label, explain]) => toggleRow(label, explain, ctx.form[toggle], {
                // iCloud Private Relay goes around the DNS filter; Force DNS turns it off
                note: toggle === 'force_dns' && ctx.form.force_dns
                    ? t('iCloud Private Relay is turned off in this network so the DNS filter works.')
                    : null,
                warning: !tpl?.unknown && tpl?.toggles?.[toggle] && !ctx.form[toggle] ? TOGGLE_WARNING[toggle]() : null,
                onchange: (e) => {
                    setValue(toggle, e.target.checked);
                    refreshSecurity();
                },
            }));
        const reset = tpl && differs(tpl)
            ? h('button', {
                type: 'button', class: 'cw-link-button',
                onclick: () => {
                    Object.assign(ctx.form, applyTemplate(ctx.form, tpl));
                    refreshSecurity();
                    ctx.onChange();
                },
            }, t('Reset to %s defaults', tpl.name))
            : null;
        // the level card never contradicts the toggles: one amber line per change
        for (const card of levelCards.querySelectorAll('.cw-level-card')) {
            card.querySelector('.cw-level-card-changes')?.remove();
            if (card.dataset.level === ctx.form.access_level) {
                const lines = levelChangeLines(ctx.form, t);
                card.classList.toggle('is-changed', lines.length > 0);
                if (lines.length) {
                    card.querySelector('.cw-level-card-text').append(h('span', { class: 'cw-level-card-changes', role: 'status' },
                        lines.map((l) => h('span', { class: 'cw-level-card-change' }, icon('warn'), l))));
                }
            } else {
                card.classList.remove('is-changed');
            }
        }
        levelWarningSlot.replaceChildren(...(levelWarning ? [levelWarning] : []));
        refreshFilter();
        securityRest.replaceChildren(
            accessLine,
            ctx.openInbound.length
                ? h('div', { class: 'cw-fact' }, icon('warn'), h('span', null, t('Some rules let connections in from the internet. Health lists them.')))
                : h('div', { class: 'cw-fact' }, icon('check'), h('span', null, t('Nobody on the internet can connect to this network'))),
            ...rows,
            ...(reset ? [h('div', { class: 'cw-reset' }, reset)] : []));
        if (!ctx.isNew) {
            renderTiles(); // "(changed)" on the type badge
        }
    }
    differsFromTemplate = () => differs(templateOf());
    refreshSecurity();
    renderTiles();
    /** "Access: ..." from the toggles as they are in the form (networks/preview) */
    const showAccess = (summary) => {
        accessLine.textContent = summary ? t('Access: %s', summary) : '';
    };

    const sections = [
        ctx.isNew
            ? card({ class: 'cw-form-section' }, h('h2', null, t('1. Type')), tiles, hint)
            : card({ class: 'cw-form-section' }, h('h2', null, t('Type')), typeLine, hint),
        card({ class: 'cw-form-section' }, h('h2', null, ctx.isNew ? t('2. Network') : t('Network')),
            h('div', { class: 'cw-grid-3' },
                labelled('name', t('Name'), text('name', { maxlength: '32' }),
                    t('Your name for it, e.g. Living room. The type sets the rules.')),
                labelled('tag', t('VLAN tag'), tagInput, tagHelp)),
            h('p', { class: 'cw-muted cw-small' }, t('The network uses the home port chosen in the setup.'))),
        // Simple mode: addresses follow the number, the type sets the rules; without an
        // address plan nothing fills them, so they are shown in Simple mode too
        (ctx.base ? advancedOnly : (x) => x)(card({ class: 'cw-form-section' }, h('h2', null, ctx.isNew ? t('3. Addresses and DNS') : t('Addresses and DNS')),
            h('div', { class: 'cw-grid-3' },
                labelled('subnet', t('Network address (IPv4)'), text('subnet')),
                labelled('prefix', t('Mask'), prefixSelect),
                labelled('gateway', t('Router address (gateway)'), text('gateway'))),
            dhcpSwitch, dhcpFields,
            h('div', { class: 'cw-grid-3' }, labelled('ipv6_mode', t('IPv6'), ipv6Select)),
            h('details', { class: 'cw-advanced' }, h('summary', null, t('Advanced')),
                h('div', { class: 'cw-grid-3' },
                    labelled('dhcp_lease', t('Lease time'), leaseSelect),
                    labelled('search_domain', t('Search domain'), text('search_domain'),
                        t('Devices use it for short names, for example printer.lan.')),
                    ...(ctx.slug ? [field(t('Interface name in OPNsense'),
                        h('input', { type: 'text', value: ctx.slug, readonly: true, class: 'cw-readonly' }),
                        t('Made from the name. Used when the name cannot be used in OPNsense.')).wrap] : []))),
            h('p', { class: 'cw-muted cw-small' }, t('The network address, gateway and DHCP range follow the VLAN tag until you change them. Conflicts are shown right away.')))),
        advancedOnly(card({ class: 'cw-form-section' }, h('h2', null, ctx.isNew ? t('4. Security') : t('Security')),
            h('p', { class: 'cw-muted' }, t('Filled in by the type. You can change everything; the type stays as a label.')), security,
            filterBlock)),
    ];

    // a field shows its message when touched, after Create, or when it is not empty and wrong
    // (an existing network loaded with a value the checks now reject)
    function render() {
        for (const [name, el] of Object.entries(errorsEl)) {
            const visible = showAll || touched.has(name);
            const message = visible ? (lastErrors[name] || '') : '';
            el.textContent = message;
            inputs[name]?.setAttribute('aria-invalid', message ? 'true' : 'false');
        }
    }
    const showErrors = (errors) => {
        lastErrors = errors || {};
        render();
        return Object.keys(lastErrors).some((name) => errorsEl[name] && (showAll || touched.has(name)));
    };
    /** show every message (Create pressed, or errors from a save); returns the first marked input */
    const revealAll = () => {
        showAll = true;
        render();
        return Object.keys(errorsEl).map((name) => lastErrors[name] && inputs[name]).find(Boolean) || null;
    };
    /** "Own settings for this network use about +X MB of memory" (networks/preview) */
    const showOwnCost = (line) => {
        ownCost.textContent = ctx.form.dns_own ? (line || '') : '';
    };
    return { sections, showErrors, revealAll, refreshSecurity, showAccess, showOwnCost, count, drawCount };
}

/** the "What will be done in OPNsense" panel */
/** a level in a choice: the one in use shows its real names under the choice, the others the website's count */
export function levelOptionText(f, label, inUse) {
    if (!f.memory) {
        return label;
    }
    return f.id !== inUse && f.about > 0
        ? t('%s — about %s names, about %s of memory', label, Number(f.about).toLocaleString(), f.memory)
        : t('%s — about %s of memory', label, f.memory);
}

/** "Balanced · 330,259 names · 12 Dec 2026" while the shown level is the one in use */
export function countLine(id, count, levelName, isInUse) {
    const p = h('p', { class: 'cw-muted cw-small cw-filter-count', id });
    const draw = (next) => {
        if (next !== undefined) {
            count = next;
        }
        p.hidden = !count || !isInUse();
        p.textContent = p.hidden ? '' : `${levelName} · ${count}`;
    };
    draw();
    return [p, draw];
}

/** right after an apply the new list is still loading: ask again every 10 s, for up to 10 minutes, while the line is on the page */
export function followCount(line, pending, ask) {
    let tries = 60;
    const next = async () => {
        if (!line.isConnected || tries-- <= 0) {
            return;
        }
        try {
            if (!(await ask())) {
                return;
            }
        } catch (e) {
            // the router is busy: try again
        }
        setTimeout(next, 10000);
    };
    if (pending) {
        setTimeout(next, 10000);
    }
}

export function planPanel() {
    const list = h('ol', { class: 'cw-plan-steps' });
    const notes = h('div', { class: 'cw-plan-notes' });
    const tech = h('pre', { class: 'cw-plan-tech' });
    const details = h('details', { class: 'cw-plan-details' }, h('summary', null, t('Show technical details')), tech);
    const status = h('p', { class: 'cw-muted' });
    const actions = h('div', { class: 'cw-plan-actions' });
    const el = h('section', { class: 'cw-plan', 'aria-live': 'polite' },
        h('h2', null, t('What will be done in OPNsense')), status, list, notes, h('div', { class: 'cw-plan-footer' }, details, actions));
    return {
        el,
        actions,
        show(preview) {
            status.textContent = '';
            list.replaceChildren(...preview.steps.map((s) => h('li', null, s)));
            notes.replaceChildren(
                // a short block of tested promises: safety is visible
                ...(preview.block ? [h('div', { class: 'cw-plan-safety' }, h('h3', null, preview.block.title),
                    h('ul', null, preview.block.lines.map((l) => h('li', null, l))))] : []),
                ...(preview.notes || []).map((n) => h('p', { class: 'cw-muted cw-small' }, n)));
            tech.textContent = JSON.stringify(preview.actions, null, 2);
            details.hidden = false;
        },
        message(text) {
            status.textContent = text;
            list.replaceChildren();
            notes.replaceChildren();
            details.hidden = true;
        },
    };
}

/** add/set, then apply; returns {ok, message} */
// saved and applied in one request: an apply that did not run takes the save back (the form stays)
async function saveAndApply(form, uuid) {
    const body = { ...toPayload(form), apply: true };
    const r = uuid ? await api(`networks/set/${encodeURIComponent(uuid)}`, body) : await api('networks/add', body);
    if (!r.apply) {
        return { ok: false, validations: r.validations, message: r.message || t('Please check the marked fields.') };
    }
    const a = r.apply;
    const id = uuid || r.uuid;
    if (a.status !== 'ok') {
        // put back: nothing ran, the input stays; otherwise it ran and failed
        return { ok: false, ran: !a.put_back, uuid: a.put_back ? uuid : id,
            message: a.errors?.[id] || a.status_msg || a.message || t('The change could not be applied.') };
    }
    return { ok: true, uuid: id };
}

function wireLiveChecks(ctx, ui, panel, uuid, onPreview) {
    const run = debounce(async () => {
        const body = { ...toPayload(ctx.form), uuid: uuid || '' };
        try {
            const preview = await api('networks/preview', body);
            if (preview.result === 'ok') {
                ui.showErrors({});
                ui.showAccess(preview.access_summary);
                ui.showOwnCost(preview.dns_own_line);
                panel.show(preview);
                onPreview(true);
            } else {
                const visible = ui.showErrors(fieldErrors(preview.validations));
                panel.message(preview.message || (visible
                    ? t('Fix the marked fields to see what will be done.')
                    : t('Fill in the form to see what will be done.')));
                onPreview(false);
            }
        } catch (e) {
            panel.message(e.message);
            onPreview(false);
        }
    }, 400);
    return run;
}

export async function renderNew(el) {
    el.replaceChildren(loading());
    const [{ templates, dns_filters: filters, dns_filter_kids: kidsExtra, dns_list_info: listInfo, router_dns: routerDns }, suggest] = await Promise.all([
        api('templates/list'), api('networks/suggest?template=iot'),
    ]);
    const existingNames = (await api('networks/search')).rows.map((r) => r.name);
    let form = emptyForm();
    const iot = templates.find((x) => x.id === 'iot') || templates[0];
    form = applyTemplate(form, iot);
    // never an empty name at the start
    form.name = uniqueName(iot.network_name, existingNames);
    form.tag = suggest.tag ? String(suggest.tag) : '';
    form = autofill(form, suggest.address_base, '', form.tag);
    form.dhcp_lease = String(suggest.dhcp_lease || 86400);

    const panel = planPanel();
    // create stays enabled: pressing it with problems marks every field
    const create = button(t('Create network'), { kind: 'primary' });
    let previewOk = false;
    const cancel = h('a', { href: '#/networks', class: 'cw-btn cw-btn-secondary' }, t('Cancel'));
    panel.actions.append(cancel, create);
    const result = h('div');
    const ctx = {
        form, templates, base: suggest.address_base, filters, kidsExtra, listInfo, routerDns, isNew: true, onChange: () => check(), existingNames,
        openInbound: suggest.open_inbound || [],
        suggestFor: (id) => api(`networks/suggest?template=${encodeURIComponent(id)}`),
    };
    const ui = buildSections(ctx);
    const check = wireLiveChecks(ctx, ui, panel, '', (ok) => { previewOk = ok; });

    create.addEventListener('click', async () => {
        if (!previewOk) {
            const first = ui.revealAll();
            result.replaceChildren(notice('error', t('Please check the marked fields.')));
            first?.focus();
            return;
        }
        create.disabled = true;
        create.textContent = t('Creating…');
        result.replaceChildren();
        try {
            const r = await saveAndApply(ctx.form, null);
            if (r.ok) {
                // back to the list, with the new card highlighted
                flash('success', t('Network "%s" was created.', ctx.form.name));
                highlightNext(`networks:${r.uuid}`);
                window.location.hash = '#/networks';
                return;
            }
            if (r.uuid) {
                flash('error', r.message);
                window.location.hash = `#/networks/${r.uuid}`;
                return;
            }
            ui.showErrors(fieldErrors(r.validations || {}));
            ui.revealAll();
            result.replaceChildren(notice('error', r.message));
        } catch (e) {
            result.replaceChildren(notice('error', e.message));
        }
        create.disabled = false;
        create.textContent = t('Create network');
    });

    el.replaceChildren(
        h('a', { href: '#/networks', class: 'cw-back' }, t('← All networks')),
        pageHeader(t('New network'), t('Choose a type, everything else is filled in.')),
        ...(suggest.address_base ? [] : [notice('warn', t('No address plan is set yet. Enter the network address yourself.'))]),
        ...ui.sections, result, panel.el);
    check();
}

export async function renderDetail(el, { uuid }) {
    // taken before the API calls, so a slow router does not let the key expire
    const part = takeHighlight(`network:${uuid}:`);
    el.replaceChildren(loading());
    const [info, { templates, dns_filters: filters, dns_filter_kids: kidsExtra, dns_list_info: listInfo, router_dns: routerDns }, suggest, all] = await Promise.all([
        api(`networks/info/${encodeURIComponent(uuid)}`), api('templates/list'), api('networks/suggest'),
        api('networks/search'),
    ]);
    if (!info.network) {
        el.replaceChildren(notice('error', t('This network does not exist (any more).')),
            h('a', { href: '#/networks', class: 'cw-link' }, t('← All networks')));
        return;
    }
    const net = info.network;
    const saved = fromNetwork(net);
    const form = fromNetwork(net);
    if (!templates.some((x) => x.id === form.template)) {
        // a type no template knows: no defaults to go back to
        templates.push({ id: form.template, name: net.template_name, description: '', icon: 'custom', access_level: form.access_level, toggles: {}, custom: false, unknown: true });
    }

    const panel = planPanel();
    panel.el.hidden = true;
    let checked = false;
    const result = h('div');
    // the "N changes not applied yet" bar
    let updateBar = () => {};
    const ctx = {
        form, templates, base: suggest.address_base, filters, kidsExtra, listInfo, routerDns, saved, isNew: false, slug: net.slug, uuid,
        inUse: net.dns_filter_in_use, dnsCount: net.dns_count,
        openInbound: suggest.open_inbound || [],
        existingNames: all.rows.filter((r) => r.uuid !== uuid).map((r) => r.name),
        onChange: () => {
            updateBar();
            const changed = !sameNetwork(ctx.form, saved);
            panel.el.hidden = !changed;
            checked = false;
            if (changed) {
                check();
            }
        },
    };
    const ui = buildSections(ctx);
    followCount(ui.count, net.dns_count_pending, async () => {
        const next = (await api(`networks/info/${encodeURIComponent(uuid)}`)).network || {};
        ui.drawCount(next.dns_count);
        return next.dns_count_pending;
    });
    const check = wireLiveChecks(ctx, ui, panel, uuid, (ok) => { checked = ok; updateBar(); });
    updateBar = trackUnsaved({
        count: () => {
            const savedPayload = toPayload(saved).network; // the lists change on the router at once
            return countChanges(toPayload(ctx.form).network, savedPayload, Object.keys(savedPayload), ['dns_allow', 'dns_block']);
        },
        panel, order: 1, ready: () => checked, discard: () => refresh(),
        apply: async () => {
            result.replaceChildren();
            const r = await saveAndApply(ctx.form, uuid);
            if (r.validations) {
                ui.showErrors(fieldErrors(r.validations));
                ui.revealAll();
                result.replaceChildren(notice('error', r.message));
            }
            return { ok: r.ok, done: !r.ok && Boolean(r.ran), message: r.ok ? t('Changes to "%s" were applied.', ctx.form.name) : r.message };
        },
    }).update;

    const statusCard = card({ class: 'cw-form-section' }, h('h2', null, t('Status')),
        h('p', null, stateBadge(net.state), ' ', net.state_message || ''),
        h('p', { class: 'cw-muted' }, t('Access: %s', net.access_summary)),
        h('p', { class: 'cw-muted cw-small' }, net.interface
            ? t('In OPNsense: interface %s (%s), device %s', net.interface, net.slug, net.vlan_device)
            : t('Not created in OPNsense yet.')),
        // Simple hides the access level: say why the access map shows this network without internet
        net.access_level === 'offline' ? simpleOnly(h('p', { class: 'cw-offline-line', 'data-cw-target': 'level' },
            t('This network has no internet: its access level is No internet. Change it in Advanced mode.'))) : null,
        toggleRow(t('Pause internet'), t('Devices in this network lose the internet until you resume it. Everything else keeps working.'),
            Boolean(net.paused), {
                id: 'cw-pause-internet',
                onchange: async (e) => {
                    const want = e.target.checked;
                    e.target.disabled = true;
                    if (!(await setPaused(uuid, net.name, want))) {
                        e.target.checked = !want;
                        e.target.disabled = false;
                    }
                },
            }),
        net.state !== 'applied' ? retryButton() : null);

    // a failed create or change opens here with the plain error and a Retry button
    function retryButton() {
        const b = button(net.state === 'error' ? t('Retry') : t('Apply now'), {
            kind: 'primary', onclick: async () => {
                b.disabled = true;
                b.textContent = t('Applying…');
                try {
                    const r = await api('networks/apply', {});
                    if (r.status === 'busy') {
                        flash('error', r.message || t('Another change is being applied right now. Try again in a moment.'));
                    } else {
                        flash(r.status === 'ok' ? 'success' : 'error', r.status === 'ok' ? t('Applied.')
                            : (r.errors?.[uuid] || r.status_msg || r.message || t('The change could not be applied.')));
                    }
                } catch (e) {
                    flash('error', e.message);
                }
                await refresh();
            },
        });
        return b;
    }

    /** exceptions and reservations that go with the network, named */
    function removedItems(removed) {
        const items = [];
        const ex = removed?.exceptions || [];
        const res = removed?.reservations || [];
        if (ex.length) {
            items.push(h('li', null, ex.length === 1 ? t('1 exception will be removed: %s', ex[0])
                : t('%d exceptions will be removed: %s', ex.length, ex.join(', '))));
        }
        if (res.length) {
            items.push(h('li', null, res.length === 1 ? t('1 device address reservation will be removed: %s', res[0])
                : t('%d device address reservations will be removed: %s', res.length, res.join(', '))));
        }
        return items;
    }

    const deleteButton = button(t('Delete network'), {
        kind: 'danger',
        onclick: async () => {
            let preview;
            try {
                preview = await api('networks/preview', { uuid, delete: '1', network: {} });
            } catch (e) {
                preview = { result: 'failed', message: e.message };
            }
            if (preview.result !== 'ok') {
                result.replaceChildren(notice('error', preview.message || t('This network cannot be deleted right now.')));
                return;
            }
            // consequences in plain words; Delete only after typing the name
            const devices = Number(net.devices || 0);
            const typed = h('input', { type: 'text', autocomplete: 'off', spellcheck: 'false', class: 'cw-confirm-input',
                'aria-label': t('Network name') });
            const body = h('div', null,
                h('ul', { class: 'cw-consequences' },
                    h('li', null, devices === 1 ? t('1 device in this network will lose its connection.')
                        : devices > 1 ? t('%d devices in this network will lose their connection.', devices)
                            : t('Devices in this network will lose their connection.')),
                    h('li', null, t('Its firewall rules and DHCP range will be removed.')),
                    ...removedItems(preview.removed),
                    h('li', null, t('VLAN %s becomes free again.', net.tag))),
                h('details', { class: 'cw-plan-details' }, h('summary', null, t('Show the steps')),
                    h('ol', { class: 'cw-plan-steps' }, preview.steps.map((s) => h('li', null, s)))),
                h('label', { class: 'cw-confirm-label' }, t('Type %s to confirm:', net.name)), typed);
            const gate = (set) => typed.addEventListener('input', () => set(nameMatches(typed.value, net.name)));
            if (!(await confirmDialog(t('Delete network "%s"?', net.name), body, t('Delete network'), 'danger', { gate }))) {
                return;
            }
            const del = await api(`networks/del/${encodeURIComponent(uuid)}`, { apply: true });
            if (!del.apply) {
                result.replaceChildren(notice('error', del.message || t('The network could not be deleted.')));
                return;
            }
            const applied = del.apply;
            if (applied.status === 'ok') {
                flash('success', t('Network "%s" was deleted.', net.name));
                window.location.hash = '#/networks';
            } else {
                flash('error', applied.errors?.[uuid] || applied.status_msg || applied.message);
                await refresh();
            }
        },
    });

    el.replaceChildren(
        ...[pausedBanner(net, uuid)].filter(Boolean),
        h('a', { href: '#/networks', class: 'cw-back' }, t('← All networks')),
        // name = where/what it is, type = the rules: both in the header
        pageHeader([h('span', { class: 'cw-header-name' }, t('%s — settings', net.name)), ' ',
            h('span', { class: 'cw-header-type' }, templateBadge(net.template, net.template_name, net.template_changed))],
        t('VLAN %s · %s', net.tag, net.subnet)),
        h('p', { class: 'cw-net-protection' }, protectionChips(net.ids,
            net.dns_filter_in_use && net.dns_filter_in_use !== 'off' ? (filters.find((f) => f.id === net.dns_filter_in_use)?.name || net.dns_filter_in_use) : '')),
        // the same count as the Overview; it opens "Who is online"
        h('p', { class: 'cw-net-devices cw-small' }, Number(net.devices || 0) > 0
            ? h('a', { href: `#/devices/${uuid}`, class: 'cw-link' }, Number(net.devices) === 1 ? t('1 device online — see who') : t('%s devices online — see who', net.devices))
            : h('span', { class: 'cw-muted' }, t('No devices online in this network'))),
        statusCard, ...ui.sections, result, panel.el,
        card({ class: 'cw-form-section cw-danger-zone' }, h('h2', null, t('Danger zone')),
            h('p', { class: 'cw-muted' }, t('Deleting removes the VLAN, the interface, the DHCP settings and the firewall rules of this network from OPNsense.')),
            deleteButton));
    // opened from the access map: the control behind the Internet cell; the hidden one of a pair is skipped
    const target = part === 'pause' ? el.querySelector('#cw-pause-internet')
        : part === 'level' ? [...el.querySelectorAll('[data-cw-target="level"]')].find((n) => n.offsetParent !== null) : null;
    if (target) {
        target.classList.add('is-highlighted');
        target.scrollIntoView({ block: 'center' });
    }
}
