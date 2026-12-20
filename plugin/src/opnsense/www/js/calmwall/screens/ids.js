/*
 * Active Protection (Suricata) card; changes run as a job on the router (cw/ids_progress.js);
 * off is one click and never refused
 */
import { h, debounce, word } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { beforeAction, trackUnsaved } from 'cw/unsaved.js';
import { followQueued, runJob } from 'cw/ids_progress.js';
import { countChanges, startsBlocking } from 'cw/payload.js';
import { api } from 'cw/api.js';
import { button, card, confirmDialog, formatTime, toggleRow } from 'cw/ui.js';
import { flash, refresh } from 'cw/flash.js';
import { toast } from 'cw/toast.js';
import { planPanel } from 'cw/screens/network_form.js';

/** the watchdog's last result as a dot + one line: working / starting / warnings only / not working / off */
export function statusLine(st, action) {
    if (!st) {
        return null;
    }
    return h('p', { class: `cw-ids-status tone-${word(st.tone)}`, role: 'status', 'data-state': st.state },
        h('span', { class: 'cw-ids-dot', 'aria-hidden': 'true' }), h('span', null, st.line), action || null);
}

function choice(group, value, selected, disabled, name, line, problem, onpick) {
    const input = h('input', { type: 'radio', name: group, value, checked: selected, disabled, onchange: () => onpick(value) });
    return h('label', { class: `cw-ids-choice ${selected ? 'is-selected' : ''} ${disabled ? 'is-disabled' : ''}`, 'data-value': value },
        input, h('span', null, h('span', { class: 'cw-ids-choice-name' }, name),
            line ? h('span', { class: 'cw-ids-choice-line' }, line) : null,
            problem ? h('span', { class: 'cw-ids-choice-problem' }, problem) : null));
}

/**
 * "Checked networks": each network with a dot; checked = this network's
 * traffic goes through Active Protection (its port is inspected and Active Protection works)
 */
function coverageCard(rows) {
    return card({ class: 'cw-form-section cw-ids-coverage' },
        h('h2', null, t('Checked networks')),
        h('p', { class: 'cw-muted cw-small' }, t("Checked = this network's traffic goes through Active Protection: its port is inspected, and the check that runs every minute sees it working.")),
        h('ul', { class: 'cw-filter-list' }, rows.map((r) => h('li', { 'data-network': r.uuid || 'lan' },
            h('span', null, h('span', { class: `cw-cov-dot tone-${word(r.tone)}`, 'aria-hidden': 'true' }), ' ',
                r.uuid ? h('a', { href: `#/networks/${r.uuid}`, class: 'cw-link' }, r.name) : r.name),
            h('span', { class: r.tone === 'green' ? 'cw-muted' : `cw-coverage-${word(r.tone)}` }, r.line)))));
}

export async function idsCard() {
    const data = await api('ids/get');
    if (data.status !== 'ok') {
        return card({ class: 'cw-form-section' }, h('h2', null, t('Active Protection')),
            h('p', { class: 'cw-muted' }, t('Active Protection could not be loaded.')));
    }
    const saved = data.ids;
    const form = { enabled: saved.enabled, level: saved.level, mode: saved.mode, where: saved.where };
    const panel = planPanel();
    panel.el.hidden = true;
    const fields = ['enabled', 'level', 'mode', 'where'];
    const changed = () => fields.some((k) => form[k] !== saved[k]);
    const body = h('div', { class: 'cw-ids-body' });
    let checked = false; // the router's check of this form is done and passed

    // last in the bar's order: the threat lists and DNS of the page apply first
    const tracker = trackUnsaved({ count: () => countChanges(form, saved, fields, []), panel, order: 9, discard: () => refresh(),
        ready: () => checked,
        ask: () => (startsBlocking(saved, form) ? askBlock(form.level) : true),
        apply: (earlier) => runJob('ids/apply', { ids: { ...form, enabled: form.enabled ? '1' : '0' } }, earlier > 0) });
    const preview = debounce(async () => {
        checked = false;
        tracker.update();
        panel.el.hidden = !changed();
        if (!changed()) {
            return;
        }
        const p = await api('ids/preview', { ids: { ...form, enabled: form.enabled ? '1' : '0' } });
        if (p.status !== 'ok') {
            panel.message(p.message || t('This cannot be saved.'));
            return;
        }
        panel.show({ steps: p.steps, notes: p.notes, actions: form,
            block: p.safety.length ? { title: t('How CalmWall keeps your network working'), lines: p.safety } : null });
        checked = true;
        tracker.update();
    }, 300);

    async function turnOff(input) {
        // off: one click, never refused or held by a question; while the engine is busy the router
        // does it in a moment
        input.disabled = true;
        const r = await api('ids/off', {});
        if (r.status === 'queued') {
            await followQueued(t('Turning off Active Protection'));
            return;
        }
        flash(r.status === 'ok' ? 'success' : 'error', r.message || t('Not saved.'));
        await refresh();
    }

    /** some network cards stop a port in blocking mode, so it is confirmed first */
    function askBlock(level) {
        const memory = saved.levels.find((l) => l.level === level)?.memory || '';
        const tick = h('input', { type: 'checkbox', class: 'cw-block-tick' });
        return confirmDialog(t('Turn on blocking?'), h('div', { class: 'cw-block-ask' },
            h('p', null, t('Blocking checks every packet. Level %d needs about %s of memory and a fast CPU; this router has %s.', level, memory, saved.ram)),
            h('p', null, saved.recommend.line),
            h('p', null, t('On some network cards blocking can stop all traffic on the port. If the router then no longer answers, turn Active Protection off on its console: option 8, then configctl calmwall ids_off.')),
            h('label', { class: 'cw-setup-tick' }, tick, h('span', null, t('I have read this')))),
        t('Turn on blocking'), 'primary', { gate: (enable) => tick.addEventListener('change', () => enable(tick.checked)) });
    }

    /** a one-step change of Active Protection as a job, with its window */
    async function oneStep(path, data, ask = null) {
        if (!(await beforeAction()) || (ask && !(await ask()))) {
            return false;
        }
        const r = await runJob(path, data);
        if (!r.ok) {
            toast(r.message, { kind: 'error' });
        }
        return r.ok;
    }

    function draw() {
        const levels = saved.levels.map((l) => choice('cw-ids-level', String(l.level), form.level === l.level,
            Boolean(l.problem) && l.level !== saved.level,
            t('Level %s: %s', l.level, l.name) + (l.level === saved.recommend.level ? ` (${t('recommended for your router')})` : ''),
            `${l.line} ${t('About %s of memory.', l.memory)}`, l.problem, (v) => { form.level = Number(v); draw(); preview(); }));
        const modes = [
            choice('cw-ids-mode', 'block', form.mode === 'block', false, t('Block threats'),
                `${t('Stops attacks and infected devices. Checks every packet; needs a stronger router.')} ${t('On some network cards blocking can stop all traffic on the port. If the router then no longer answers, turn Active Protection off on its console: option 8, then configctl calmwall ids_off.')}`,
                null, (v) => { form.mode = v; draw(); preview(); }),
            choice('cw-ids-mode', 'alert', form.mode === 'alert', false, t('Only warn me'),
                t('Nothing is blocked, you only get a warning. Lighter on the router.'), null, (v) => { form.mode = v; draw(); preview(); }),
        ];
        const wheres = [
            choice('cw-ids-where', 'home', form.where === 'home', false, t('Home networks (recommended)'),
                t('Checks traffic of your devices. Alerts name the device (e.g. Smart TV). Uses more CPU: every network is checked.'), null,
                (v) => { form.where = v; draw(); preview(); }),
            choice('cw-ids-where', 'wan', form.where === 'wan', false, t('Internet connection only'),
                t('Checks traffic at the internet connection. Uses less CPU, but alerts only say "this router", not which device. Good for slow routers.'), null,
                (v) => { form.where = v; draw(); preview(); }),
        ];
        const onOff = toggleRow(t('Active Protection'), saved.enabled ? saved.summary : t('Notices attacks and infected devices and stops them (Suricata IPS with the free ET Open rules).'),
            form.enabled, { onchange: (e) => {
                if (!e.target.checked && saved.enabled) {
                    turnOff(e.target);
                    return;
                }
                form.enabled = e.target.checked;
                draw();
                preview();
            } });
        body.replaceChildren(...[
            statusLine(saved.status, saved.fallback ? button(t('Try blocking again'), { kind: 'primary', onclick: async (e) => {
                    e.target.disabled = true;
                    e.target.disabled = await oneStep('ids/try_block', {}, () => askBlock(saved.level));
                } }) : null),
            onOff,
            h('p', { class: 'cw-muted cw-small' }, saved.recommend.line),
            form.enabled ? [
                h('h3', null, t('Level')), h('div', { class: 'cw-ids-choices', role: 'radiogroup' }, levels),
                h('h3', null, t('What happens with a threat')), h('div', { class: 'cw-ids-choices cols-2', role: 'radiogroup' }, modes),
                h('h3', null, t('Where to check')), h('div', { class: 'cw-ids-choices cols-2', role: 'radiogroup' }, wheres),
                h('details', { class: 'cw-ids-safe' }, h('summary', null, t('How this stays safe')),
                    h('ul', null, saved.safety.map((l) => h('li', null, l)))),
            ] : null].flat().filter(Boolean));
    }
    draw();

    // the router groups per signature, device and day, so a row is one day: "today" only when it is today
    const repeats = (r) => {
        const d = new Date(r.time * 1000);
        const time = d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
        const once = Number(r.count) === 1;
        return d.toDateString() === new Date().toDateString()
            ? (once ? t('once today, at %s', time) : t('%s times today, last %s', r.count, time))
            : (once ? t('once on %s, at %s', d.toLocaleDateString(), time) : t('%s times on %s, last %s', r.count, d.toLocaleDateString(), time));
    };
    const allowedSids = new Set(saved.allowed.map((a) => a.sid));
    // an exception is per threat (signature) for the whole router: say so, and show it on
    // every row of that threat
    const rowsOf = (sid) => saved.recent.filter((x) => x.sid === sid).length;
    const nameOf = (sid) => saved.allowed.find((a) => a.sid === sid)?.name || saved.recent.find((x) => x.sid === sid)?.signature || t('Signature %s', sid);
    const recent = saved.recent.length
        ? h('ul', { class: 'cw-threat-list' }, saved.recent.map((r) => h('li', { 'data-sid': r.sid },
            h('span', { class: 'cw-threat-what' }, r.signature,
                // repeats grouped per signature, device and day; the device by name
                h('small', null, [(r.count || 1) > 1 ? repeats(r) : formatTime(r.time),
                    r.who || (r.device ? t('%s in %s', r.device, r.network) : t('this router')),
                    r.blocked ? t('blocked') : t('warning only')].join(' · '))),
            allowedSids.has(r.sid) ? h('span', { class: 'cw-ids-excepted' }, t('only warns now — your exception'))
            : r.blocked ? button(t('This blocked something I need'), { onclick: async (e) => {
                const n = rowsOf(r.sid);
                const ok = await confirmDialog(t('Let this through?'), h('div', null,
                    h('p', null, n === 1
                        ? t('"%s" will only warn from now on — for every device in every network (1 recent row of this threat).', r.signature)
                        : t('"%s" will only warn from now on — for every device in every network (%s recent rows of this threat).', r.signature, n)),
                    h('p', { class: 'cw-muted cw-small' }, t('Active Protection cannot make an exception for one device or one network. You can undo this under "Let through by you".'))),
                    t('Let it through'));
                if (!ok) {
                    return;
                }
                e.target.disabled = true;
                e.target.disabled = await oneStep('ids/allow', { sid: String(r.sid), device: r.device, name: r.signature });
            } }) : null)))
        : h('p', { class: 'cw-muted cw-small' }, saved.recent_read === false ? t('The recent threats could not be read.') : t('No threats seen recently.'));
    const allowed = saved.allowed.length
        ? h('ul', { class: 'cw-threat-list cw-ids-allowed' }, saved.allowed.map((a) => h('li', { 'data-sid': a.sid },
            h('span', { class: 'cw-threat-what' }, nameOf(a.sid),
                h('small', null, [t('Signature %s', a.sid), t('only warns, for every device in every network'),
                    a.device ? t('let through when %s was blocked, %s', a.device, formatTime(a.time)) : formatTime(a.time)].join(' · '))),
            button(t('Undo'), { onclick: async (e) => {
                e.target.disabled = true;
                e.target.disabled = await oneStep('ids/unallow', { sid: String(a.sid) });
            } }))))
        : null;

    return h('div', { class: 'cw-ids' },
        card({ class: 'cw-form-section cw-ids-card' }, h('h2', null, t('Active Protection')), body),
        panel.el,
        coverageCard(saved.coverage || []),
        card({ class: 'cw-form-section cw-ids-recent' }, h('h2', null, t('Recent threats')), recent,
            allowed ? [h('h3', null, t('Let through by you')), allowed] : null));
}
