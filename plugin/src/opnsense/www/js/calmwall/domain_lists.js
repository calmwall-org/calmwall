/*
 * "Always allow" | "Always block". With opts.commit each entry applies at once without a confirm
 * window (a list change cannot cut access); without it the lists are part of the form until Create.
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { checkDomain } from 'cw/payload.js';

/**
 * opts: {name, scope, allow, block, savedAllow, savedBlock, idPrefix, onChange(allow, block),
 *        commit?(which, op, domain) -> Promise<{ok, message, allow, block}>}
 * @returns {HTMLElement}
 */
export function domainLists(opts) {
    const state = { allow: [...opts.allow], block: [...opts.block] };
    const saved = { allow: [...(opts.savedAllow || [])], block: [...(opts.savedBlock || [])] };
    const prefix = opts.idPrefix || 'cw-domains';
    const el = h('div', { class: 'cw-domain-lists' });
    const changed = () => opts.onChange([...state.allow], [...state.block]);
    let busy = null; // the domain being saved
    let pendingWhich = null;
    /** commit mode: save and apply one entry, then show the router's lists */
    const commit = async (which, op, domain) => {
        busy = domain;
        pendingWhich = which;
        draw();
        const r = await opts.commit(which, op, domain);
        busy = null;
        pendingWhich = null;
        if (r.ok && r.allow) {
            setLists(r.allow, r.block);
        } else {
            draw();
        }
        if (!r.ok) {
            el.querySelector(`#${prefix}-${which}-error`).textContent = r.message || '';
        }
        return r.ok;
    };
    /** the lists as they are now on the router (after an instant change or its Undo) */
    const setLists = (allow, block) => {
        state.allow = [...allow];
        state.block = [...block];
        saved.allow = [...allow];
        saved.block = [...block];
        draw();
        changed();
    };

    function column(which) {
        const other = which === 'allow' ? 'block' : 'allow';
        const id = `${prefix}-${which}`;
        const input = h('input', { type: 'text', id: `${id}-input`, autocomplete: 'off', spellcheck: 'false',
            autocapitalize: 'off', placeholder: 'example.com', 'aria-describedby': `${id}-error` });
        const error = h('p', { class: 'cw-field-error', id: `${id}-error`, role: 'alert' });
        const add = () => {
            const r = checkDomain(input.value, state[which], state[other], which, t);
            if (r.error) {
                error.textContent = r.error;
                input.setAttribute('aria-invalid', 'true');
                return;
            }
            if (opts.commit) {
                input.value = '';
                commit(which, 'add', r.domain).then(() => el.querySelector(`#${id}-input`)?.focus());
                return;
            }
            state[which].push(r.domain);
            input.value = '';
            draw();
            changed();
            el.querySelector(`#${id}-input`)?.focus();
        };
        input.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                add();
            }
        });
        input.addEventListener('input', () => {
            error.textContent = '';
            input.removeAttribute('aria-invalid');
        });
        const removed = opts.commit ? [] : saved[which].filter((d) => !state[which].includes(d));
        const rows = [
            ...state[which].map((d) => h('li', { class: `cw-domain-row${busy === d ? ' is-busy' : ''}`, 'data-domain': d },
                h('span', { class: 'cw-domain-name' }, d),
                // added on this page: "new · not applied yet" until Apply
                saved[which].includes(d) ? null : [h('span', { class: 'cw-domain-mark is-new' }, t('new')),
                    h('span', { class: 'cw-domain-pending' }, t('not applied yet'))],
                h('button', { type: 'button', class: 'cw-domain-remove', 'aria-label': t('Remove %s', d), title: t('Remove %s', d),
                    disabled: busy !== null,
                    onclick: () => {
                        if (opts.commit) {
                            commit(which, 'remove', d);
                            return;
                        }
                        state[which] = state[which].filter((x) => x !== d);
                        draw();
                        changed();
                    } }, '✕'))),
            // being added (commit mode): shown at once, greyed until the router answers
            ...(busy !== null && !state[which].includes(busy) && pendingWhich === which
                ? [h('li', { class: 'cw-domain-row is-busy', 'data-domain': busy }, h('span', { class: 'cw-domain-name' }, busy),
                    h('span', { class: 'cw-domain-pending' }, t('applying…')))] : []),
            ...removed.map((d) => h('li', { class: 'cw-domain-row is-removed', 'data-domain': d },
                h('span', { class: 'cw-domain-name' }, d),
                h('span', { class: 'cw-domain-mark' }, t('removed on Save')),
                h('span', { class: 'cw-domain-pending' }, t('not applied yet')),
                h('button', { type: 'button', class: 'cw-link cw-domain-restore',
                    onclick: () => { state[which].push(d); draw(); changed(); } }, t('Restore')))),
        ];
        return h('section', { class: `cw-domain-col is-${which}`, 'data-list': which },
            // whose list it is, in the title: "Always allow — router-wide"
            h('h4', null, which === 'allow' ? t('Always allow') : t('Always block'), opts.scope ? ` — ${opts.scope}` : ''),
            h('p', { class: 'cw-muted cw-small' }, which === 'allow'
                ? t('Never blocked in %s, whatever the level.', opts.name)
                : t('Blocked in %s, whatever the level.', opts.name)),
            rows.length ? h('ul', { class: 'cw-domain-list' }, rows)
                : h('p', { class: 'cw-muted cw-small cw-domain-empty' }, t('No domains.')),
            h('div', { class: 'cw-domain-add' },
                h('label', { class: 'cw-sr-only', for: `${id}-input` }, which === 'allow' ? t('Domain to always allow') : t('Domain to always block')),
                input,
                h('button', { type: 'button', class: 'cw-btn cw-btn-secondary', id: `${id}-add`, onclick: add, disabled: busy !== null }, t('Add'))),
            error);
    }

    function draw() {
        el.replaceChildren(
            h('div', { class: 'cw-domain-cols' }, column('allow'), column('block')),
            h('p', { class: 'cw-muted cw-small' }, opts.commit
                ? t('A domain also covers all its subdomains (mail.example.com, …). Changes take effect within 1–5 minutes. A device that already opened the site may keep it a little longer.')
                : t('A domain also covers all its subdomains (mail.example.com, …). Changes take effect with "Apply".')),
            h('p', { class: 'cw-muted cw-small' }, t('To find the blocked name: the browser\'s error page shows it (for example "example.com\'s server IP address could not be found").')));
    }
    draw();
    el.setName = (name) => { opts.name = name; draw(); };
    el.setLists = setLists;
    return el;
}
