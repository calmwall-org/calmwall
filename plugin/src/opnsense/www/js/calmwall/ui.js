/*
 * shared UI pieces in the CalmWall style
 */
import { h, svg, word } from 'cw/dom.js';
import { ICONS } from 'cw/icons.js';
import { t } from 'cw/i18n.js';
import { isViewOnly } from 'cw/mode.js';

export function icon(name) {
    return svg(ICONS[name] || ICONS.custom);
}

export function pageHeader(title, subtitle, action) {
    return h('header', { class: 'cw-page-header' },
        h('div', null, h('h1', null, title), subtitle ? h('p', { class: 'cw-subtitle' }, subtitle) : null),
        action || null);
}

export function card(attrs, ...children) {
    return h('section', { ...(attrs || {}), class: `cw-card ${attrs?.class || ''}`.trim() }, ...children);
}

export function badge(text, kind) {
    return h('span', { class: `cw-badge cw-badge-${kind || 'neutral'}` }, text);
}

/** template id -> badge colour (Trusted blue, Guests purple, IoT amber, offline grey) */
/** where the network came from; "Guests (changed)" when its toggles differ from the template */
export function templateBadge(templateId, name, changed = false) {
    const kinds = { trusted: 'blue', guests: 'purple', iot: 'amber', media: 'pink', cameras: 'grey', kids: 'green' };
    return badge(changed ? t('%s (changed)', name) : name, kinds[templateId] || 'neutral');
}

export function stateBadge(state) {
    const map = {
        applied: [t('Applied'), 'ok'],
        pending: [t('Pending'), 'warn'],
        error: [t('Needs attention'), 'error'],
        deleting: [t('Deleting'), 'neutral'],
    };
    const [text, kind] = map[state] || [state, 'neutral'];
    return badge(text, kind);
}

export function button(text, attrs) {
    const kind = attrs?.kind || 'secondary';
    const a = { type: 'button', ...attrs, class: `cw-btn cw-btn-${kind} ${attrs?.class || ''}`.trim() };
    delete a.kind;
    return h('button', a, text);
}

/**
 * a button that changes the router; in View only it stays visible, so the page looks the same,
 * but it is disabled and says why
 */
export function changeButton(text, attrs) {
    if (!isViewOnly()) {
        return button(text, attrs);
    }
    const hint = t('View only: CalmWall changes nothing');
    const b = button(text, { ...attrs, onclick: null, disabled: true, title: hint, 'aria-disabled': 'true' });
    return h('span', { class: 'cw-view-locked' }, b, h('span', { class: 'cw-view-hint' }, hint));
}

export function linkButton(text, href, kind) {
    return h('a', { href, class: `cw-btn cw-btn-${kind || 'primary'}` }, text);
}

export function notice(kind, ...children) {
    return h('div', { class: `cw-notice cw-notice-${kind}`, role: kind === 'error' ? 'alert' : 'status' }, ...children);
}

/** for a few minutes after the home network moved to its new addresses */
export function justMovedNotice() {
    return notice('info', h('p', { class: 'cw-just-moved' }, t('Your network has just changed. Devices need a few minutes; this is not a fault. If a device still has no internet, turn its Wi-Fi off and on.')));
}

export function loading() {
    return h('div', { class: 'cw-loading', role: 'status' }, t('Loading…'));
}

/** a labelled input; returns {wrap, input, error} */
export function field(label, input, help) {
    const id = input.id || `cw-f-${Math.random().toString(36).slice(2, 9)}`;
    input.id = id;
    const error = h('div', { class: 'cw-field-error', id: `${id}-error`, 'aria-live': 'polite' });
    input.setAttribute('aria-describedby', `${id}-error`);
    const wrap = h('div', { class: 'cw-field' },
        h('label', { for: id }, label), input,
        help ? h('div', { class: 'cw-field-help' }, help) : null, error);
    return { wrap, input, error };
}

/** an on/off switch row: label, one-line explanation, optional note */
export function toggleRow(label, explanation, checked, { disabled, note, warning, onchange, id } = {}) {
    const input = h('input', { type: 'checkbox', role: 'switch', checked, disabled, onchange });
    return h('label', { class: `cw-toggle-row ${disabled ? 'is-disabled' : ''}`, id },
        h('span', { class: 'cw-toggle-text' },
            h('span', { class: 'cw-toggle-label' }, label),
            h('span', { class: 'cw-toggle-explain' }, explanation),
            warning ? h('span', { class: 'cw-toggle-warning', role: 'status' }, icon('warn'), warning) : null,
            note ? h('span', { class: 'cw-toggle-note' }, note) : null),
        h('span', { class: 'cw-switch' }, input, h('span', { class: 'cw-switch-track', 'aria-hidden': 'true' })));
}

/**
 * the three levels of Simple mode and the wizard, named as in Advanced; only the level
 * recommended for this router is marked
 */
export function idsChoices(recommendLevel) {
    const mark = (level) => (level === Number(recommendLevel) ? ` (${t('recommended for your router')})` : '');
    return [['basic', t('Minimal') + mark(1)], ['recommended', t('Balanced') + mark(3)], ['maximum', t('Maximum') + mark(5)]];
}

/** status of a network as a small dot + word (cards and rows) */
export function stateDot(state) {
    const map = {
        applied: [t('Applied'), 'ok'],
        pending: [t('Pending'), 'warn'],
        error: [t('Needs attention'), 'error'],
        deleting: [t('Deleting'), 'neutral'],
    };
    const [text, kind] = map[state] || [state, 'neutral'];
    return h('span', { class: `cw-dot cw-dot-${kind}` }, text);
}

/** a paused network: same dot style as the state */
export function pausedDot() {
    return h('span', { class: 'cw-dot cw-dot-warn' }, t('Internet paused'));
}

/** network card on the Networks page */
export function networkCard(net) {
    const tag = net.tag ? t('VLAN %s · %s', net.tag, net.subnet) : net.subnet;
    return card({ class: 'cw-network-card', 'data-network': net.uuid },
        h('div', { class: 'cw-network-card-head' },
            h('h3', null, net.name), templateBadge(net.template, net.template_name, net.template_changed)),
        h('div', { class: 'cw-muted' }, tag),
        h('div', null, t('Access: %s', net.access_summary)),
        ...(net.level_changes || []).map((l) => h('div', { class: 'cw-level-change' }, icon('warn'), l)),
        h('div', { class: 'cw-network-card-state' }, net.paused ? pausedDot() : stateDot(net.state),
            net.state !== 'applied' && net.state_message ? h('span', { class: 'cw-muted cw-small' }, ` ${net.state_message}`) : null),
        h('a', { href: `#/networks/${net.uuid}`, class: 'cw-link' }, t('Settings →')));
}

/**
 * the LAN as the first row of the Networks page: the same rows as the Overview
 * table; it is not a CalmWall network: no settings page here and no Delete; its DNS is on the DNS page
 */
export function lanCard(lan) {
    return card({ class: 'cw-network-card is-lan', 'data-network': 'lan' },
        h('div', { class: 'cw-network-card-head' }, h('h3', null, lan.name), templateBadge('trusted', lan.template_name)),
        h('div', { class: 'cw-muted' }, [t('Home · main network'), lan.subnet].filter(Boolean).join(' · ')),
        lan.access_summary ? h('div', null, t('Access: %s', lan.access_summary)) : null,
        h('div', { class: 'cw-network-card-state' }, stateDot('applied')),
        h('a', { href: '#/dns-settings', class: 'cw-link' }, t('DNS →')));
}

export function lanRow(lan) {
    return h('a', { href: '#/dns-settings', class: 'cw-network-row is-lan', 'data-network': 'lan' },
        h('span', { class: 'cw-network-row-name' }, lan.name, ' ', h('span', { class: 'cw-muted cw-small' }, t('Home · main network'))),
        h('span', { class: 'cw-muted' }, ''),
        h('span', { class: 'cw-network-row-type' }, templateBadge('trusted', lan.template_name)),
        stateDot('applied'),
        h('span', { class: 'cw-network-row-access' }, lan.access_summary));
}

/** column titles of the list view of Networks (the type is a column) */
export function networkRowHead() {
    return h('div', { class: 'cw-network-row cw-network-row-head', 'aria-hidden': 'true' },
        h('span', null, t('Name')), h('span', null, t('VLAN')), h('span', null, t('Type')),
        h('span', null, t('State')), h('span', null, t('Access')));
}

/** one line per network: the list view of Networks */
export function networkRow(net) {
    return h('a', { href: `#/networks/${net.uuid}`, class: 'cw-network-row', 'data-network': net.uuid },
        h('span', { class: 'cw-network-row-name' }, net.name),
        h('span', { class: 'cw-muted' }, net.tag ? t('VLAN %s', net.tag) : ''),
        h('span', { class: 'cw-network-row-type' }, templateBadge(net.template, net.template_name, net.template_changed)),
        net.paused ? pausedDot() : stateDot(net.state),
        h('span', { class: 'cw-network-row-access' }, net.access_summary,
            ...(net.level_changes || []).map((l) => h('span', { class: 'cw-level-change' }, icon('warn'), l))));
}

export { formatTime } from 'cw/i18n.js';

/** simple modal dialog; resolves true/false */
/**
 * modal confirm. options.gate(setEnabled): the confirm button starts disabled and the caller
 * enables it (e.g. after the network name was typed, or a choice was made)
 */
export function confirmDialog(title, body, confirmText, kind, options = {}) {
    return new Promise((resolve) => {
        const close = (value) => {
            overlay.remove();
            document.removeEventListener('keydown', onKey);
            document.removeEventListener('keydown', guard, true);
            document.removeEventListener('keyup', guard, true);
            resolve(value);
        };
        // a key that was already down when the box opened (a held or double Enter, a Space let go)
        // never answers it: only a key pressed while the box is open does
        const pressed = new Set();
        const guard = (e) => {
            if (e.key !== 'Enter' && e.key !== ' ') {
                return;
            }
            const stale = e.type === 'keydown' ? e.repeat : !pressed.has(e.key);
            if (e.type === 'keydown' && !e.repeat) {
                pressed.add(e.key);
            }
            if (stale) {
                e.preventDefault();
                e.stopPropagation();
            }
        };
        const onKey = (e) => {
            if (e.key === 'Escape') {
                close(false);
            }
        };
        const ok = button(confirmText, { kind: kind || 'primary', onclick: () => close(true) });
        const cancel = button(options.cancelText || t('Cancel'), { onclick: () => close(false) });
        if (options.gate) {
            ok.disabled = true;
            options.gate((enabled) => { ok.disabled = !enabled; });
        }
        const overlay = h('div', { class: 'cw-modal-overlay' },
            h('div', { class: 'cw-modal', role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
                h('h2', null, title), h('div', { class: 'cw-modal-body' }, body),
                h('div', { class: 'cw-modal-actions' }, cancel, ok)));
        document.addEventListener('keydown', onKey);
        document.addEventListener('keydown', guard, true);
        document.addEventListener('keyup', guard, true);
        document.body.append(overlay);
        // the safe answer has the focus: going on takes a deliberate Tab or click
        (options.gate ? overlay.querySelector('input') || cancel : cancel).focus();
    });
}

/**
 * "Active Protection ✓ · DNS filter: Balanced" for one network;
 * ids: {tone, checked, line} from the router; checked = this network's traffic goes through Active Protection
 */
export function protectionChips(ids, filterName) {
    const chip = (cls, text, title) => h('span', { class: `cw-chip ${cls}`, title }, text);
    return h('span', { class: 'cw-protection-chips' },
        ids ? chip(`tone-${word(ids.tone)}`, ids.short || (ids.checked ? t('Active Protection ✓') : t('Active Protection: not checked')), ids.line) : null,
        // undefined = not known (no monitoring numbers): no chip rather than a wrong "off"
        filterName === undefined ? null : chip(filterName ? 'tone-green' : 'tone-grey', filterName ? t('DNS filter: %s', filterName) : t('DNS filter: off')));
}
