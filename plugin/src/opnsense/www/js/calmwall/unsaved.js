/*
 * the app-wide bar for changes not applied yet; a refused block stops the rest and keeps the
 * input; a block that ran and failed does not stop them
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { button, confirmDialog } from 'cw/ui.js';
import { flash, refresh } from 'cw/flash.js';
import { toast } from 'cw/toast.js';

// one per block: {count(), panel?, apply() -> {ok, message, done?}, discard(), order?, ready?(), ask?(), quiet?, label?}
let trackers = [];
let bar = null;
let text = null;
let applyButton = null;
let applying = false;

function changesText(n) {
    return n === 1 ? t('1 change not applied yet') : t('%s changes not applied yet', n);
}

function discardTitle(n) {
    return n === 1 ? t('Discard 1 change?') : t('Discard %s changes?', n);
}

function ensureBar() {
    if (bar) {
        return;
    }
    text = h('span', { class: 'cw-unsaved-text' });
    applyButton = button(t('Apply'), { kind: 'primary', onclick: () => applyChanges() });
    bar = h('div', { class: 'cw-unsaved-bar', role: 'region', 'aria-label': t('Changes not applied yet'), hidden: true },
        h('span', { class: 'cw-unsaved-dot', 'aria-hidden': 'true' }), text,
        h('span', { class: 'cw-unsaved-actions' },
            button(t('Cancel'), { onclick: () => cancelChanges() }), applyButton));
    document.body.append(bar);
}

const countOf = (tr) => {
    try {
        return Number(tr.count()) || 0;
    } catch (e) {
        return 0;
    }
};

/** the number of changes on the current page (0 when none or no block tracks them) */
export function unsavedCount() {
    return trackers.reduce((n, tr) => n + countOf(tr), 0);
}

// a quiet block (the router's own pending rule update) is not the user's input: leaving loses nothing
// while the bar applies, the change is on its way: the confirm window asks before a close itself
const inputCount = () => (applying ? 0 : trackers.reduce((n, tr) => n + (tr.quiet ? 0 : countOf(tr)), 0));

function draw() {
    if (!bar) {
        return;
    }
    const n = unsavedCount();
    bar.hidden = n === 0;
    document.body.classList.toggle('has-unsaved-bar', n > 0);
    // a block that is not the user's input says what it is instead of "1 change"
    const shown = trackers.filter((tr) => countOf(tr) > 0);
    text.textContent = !n ? '' : shown.length === 1 && shown[0].label ? shown[0].label : changesText(n);
    applyButton.disabled = applying || trackers.some((tr) => countOf(tr) > 0 && tr.ready && !tr.ready());
}

/**
 * opts: {count(), apply(), discard(), panel?, order? (lower first), ready?() (its check is done),
 * ask?() (asked before anything is sent; false sends nothing)}; call update() after each form change
 */
export function trackUnsaved(opts) {
    ensureBar();
    trackers.push(opts);
    draw();
    return { update: () => { if (trackers.includes(opts)) { draw(); } } };
}

/** the page is gone (navigation): no bar, nothing to ask */
export function clearUnsaved() {
    trackers = [];
    draw();
}

/**
 * a block's apply(): its set with "apply": true; not saved, or saved and put back because the
 * apply did not run: {ok: false}, the input stays; ran and failed: {ok: false, done: true}
 */
export async function saveApply(path, body, okText) {
    const { api } = await import('cw/api.js');
    const r = await api(path, { ...body, apply: true });
    const refused = !r.apply;
    const a = r.apply || {};
    const message = refused ? (r.message || Object.values(r.validations || {}).join(' ') || t('Not saved.'))
        : (a.status_msg || a.message || t('The change could not be applied.'));
    const ok = !refused && a.status === 'ok';
    return { ok, done: !refused && !ok && !a.put_back, message: ok ? okText : message, answer: r };
}

/** apply: every changed block once, in order; the first refusal stops and keeps the input */
export async function applyChanges() {
    const changed = trackers.filter((tr) => countOf(tr) > 0).sort((a, b) => (a.order || 0) - (b.order || 0));
    if (!changed.length || applying) {
        return;
    }
    const waiting = changed.find((tr) => tr.ready && !tr.ready());
    if (waiting) {
        waiting.panel?.el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        return;
    }
    for (const tr of changed) {
        if (tr.ask && !(await tr.ask())) {
            return;
        }
    }
    applying = true;
    draw();
    let said = '';
    let failed = ''; // a block that ran and failed: its reason wins over any success
    try {
        let earlier = 0; // blocks applied before this one: a later failure does not undo them
        for (const tr of changed) {
            let r;
            try {
                r = await tr.apply(earlier);
            } catch (e) {
                r = { ok: false, message: e.message };
            }
            if (!r.ok && r.done) {
                // it ran and failed: the blocks after it are still applied, then the page shows the router's real state
                failed = failed || r.message || t('The change could not be applied.');
                continue;
            }
            if (!r.ok) {
                // nothing of this block changed on the router: its input stays, and leaving still asks
                if (failed) {
                    toast(failed, { kind: 'error' });
                }
                toast(r.message || t('The change could not be applied.'), { kind: 'error' });
                tr.panel?.el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            earlier++;
            said = r.message || ''; // what the last block says when it worked (a job's own window says it itself)
        }
    } finally {
        applying = false;
        draw();
    }
    clearUnsaved();
    if (failed || said) {
        flash(failed ? 'error' : 'success', failed || said);
    }
    await refresh();
}

async function cancelChanges() {
    if (applying) {
        return;
    }
    const n = inputCount();
    if (!n) {
        // only what the router itself has pending (a rules update): not now, until the page opens again
        trackers = [];
        draw();
        return;
    }
    if (!(await confirmDialog(discardTitle(n), h('p', null, t('The page goes back to the applied settings.')), t('Discard'), 'danger'))) {
        return;
    }
    const first = trackers[0];
    clearUnsaved();
    first?.discard();
}

/** before leaving the page: true when there is nothing to lose or the user agreed */
export async function confirmLeave() {
    const n = inputCount();
    if (!n) {
        return true;
    }
    const ok = await confirmDialog(discardTitle(n), h('p', null, t('These changes are not applied yet. Leave the page without them?')), t('Discard'), 'danger');
    if (ok) {
        clearUnsaved();
    }
    return ok;
}

/** a one-step action (an exception, Stop, Off, ...) reloads the page: changes not applied yet go first */
export async function beforeAction() {
    return confirmLeave();
}

// a reload or a closed tab with changes on the page: the browser asks
window.addEventListener('beforeunload', (e) => {
    if (inputCount()) {
        e.preventDefault();
        e.returnValue = '';
    }
});
