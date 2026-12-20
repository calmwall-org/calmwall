/*
 * the confirm window after a change: a request that gets through over a new connection keeps the
 * change; when none does for 2 minutes, the router undoes it by itself
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { button } from 'cw/ui.js';
import { signedOut } from 'cw/signedout.js';

const FIRST_TRY = 3500; // after the router dropped the old connections
const EVERY = 2000;
const TRY_TIMEOUT = 4000;
const SHOW_KEEP_AFTER = 20000; // a "Try again now" button when the check is slow
let active = null;

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const clock = (ms) => new Date(ms).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });

async function tryConfirm(id) {
    try {
        const r = await api('changes/confirm', { id }, { timeout: TRY_TIMEOUT, quiet: true });
        return r?.status === 'ok' ? 'ok' : (r?.answer || 'failed');
    } catch (e) {
        return 'unreachable';
    }
}

/** resolves true only when confirmed; otherwise the page says what happened and never resolves */
export function waitForConfirm(c) {
    if (active) {
        return active;
    }
    active = run(c).finally(() => { active = null; });
    return active;
}

/** after a login change the session ends, so only the next login can confirm */
const LOGIN_AFTER = 5; // seconds: the watcher ends the sessions 3 s after the switch

function loginBox(c) {
    const undoAt = Date.now() + Math.max(10, Number(c.left ?? 300)) * 1000;
    signedOut({
        force: true,
        title: t('Log in again to keep this change'),
        lead: [c.summary ? h('p', { class: 'cw-muted' }, t('Change: %s', c.summary)) : null,
            c.warning ? h('p', { class: 'cw-confirm-failed' }, c.warning) : null,
            h('p', null, c.login?.code ? t('Your login has ended. Log in again with your user name, the code and your password.')
                : t('Your login has ended. Log in again with your new password.')),
            h('p', { class: 'cw-small cw-muted' }, t('If you do not log in before %s, the old login comes back by itself.', clock(undoAt)))],
        codeHint: Boolean(c.login?.code),
        class: 'cw-confirm-login',
        button: t('Log in again'),
        returnTo: location.hash.startsWith('#/setup') ? location.hash : '#/security',
        // a warning to read (the console and SSH password did not follow): the user clicks on
        after: c.warning ? 0 : LOGIN_AFTER,
    });
    return new Promise(() => {}); // this session ends; the new login confirms (resumePending)
}

async function run(c) {
    if (c.login && !c.login.new) {
        return loginBox(c);
    }
    const started = Date.now();
    const leftMs = Math.max(10, Number(c.left ?? 120)) * 1000;
    const undoAt = started + leftMs;
    const text = h('p', null, t('Checking that you can still reach the router…'));
    const what = h('p', { class: 'cw-muted' }, c.summary ? t('Change: %s', c.summary) : '');
    // the change did not fully work: this box says nothing that reads as success
    const failed = c.failed_step ? h('p', { class: 'cw-confirm-failed' }, t('This step failed: %s.', c.failed_step)) : null;
    const hint = h('p', { class: 'cw-small cw-muted' }, t('Keep this page open for a few seconds.'));
    const actions = h('div', { class: 'cw-modal-actions' });
    const box = h('div', { class: 'cw-modal', role: 'alertdialog', 'aria-live': 'polite', 'aria-label': t('Checking the change') },
        h('h2', null, t('Checking the change')), text, what, failed, hint, actions);
    // its own class: page navigation removes dialogs, never this one
    const overlay = h('div', { class: 'cw-confirm-overlay cw-modal-overlay-keep' }, box);
    document.body.append(overlay);

    let keepShown = false;
    let now = false;
    let open = false;
    let known = false; // the router's own outcome; without it the page cannot say what happened
    // closing the page before the confirm undoes the change: the browser asks first
    const stay = (e) => {
        e.preventDefault();
        e.returnValue = t('If you close this page now, the change is undone automatically.');
    };
    window.addEventListener('beforeunload', stay);
    const done = () => window.removeEventListener('beforeunload', stay);
    await sleep(FIRST_TRY);
    // the router's own answer decides: the page waits for "put back" a little longer than its own
    // count before it says so itself, and never gives up while the router says the window is open
    while (open || Date.now() < undoAt + 5000) {
        const answer = await tryConfirm(c.id);
        open = answer === 'wait' || answer === 'not_yours';
        if (answer === 'ok') {
            done();
            overlay.remove();
            return true;
        }
        if (answer === 'wait') {
            // the router has not reset the old connections yet: try again shortly
            await sleep(500);
            continue;
        }
        if (answer === 'confirmed') {
            // confirmed elsewhere (at the new address, or by another page of the same login)
            done();
            overlay.remove();
            return true;
        }
        if (answer === 'not_yours') {
            // the window is still open and can still roll back: only another page can confirm it
            text.textContent = c.login ? t('Waiting for the new login…') : t('Waiting for the confirm…');
        }
        if (answer === 'rolled_back' || answer === 'rollback_failed' || answer === 'not_pending') {
            known = answer !== 'not_pending' && answer;
            break; // undone, not undone, or no longer known: never shown as done
        }
        if (!keepShown && Date.now() - started > SHOW_KEEP_AFTER) {
            keepShown = true;
            text.textContent = t('The router does not answer yet.');
            hint.textContent = t('If it stays like this, the change is undone at %s.', clock(undoAt));
            actions.replaceChildren(button(t('Try again now'), { kind: 'primary', onclick: () => { now = true; } }));
        }
        for (let waited = 0; waited < EVERY && !now; waited += 250) {
            await sleep(250);
        }
        now = false;
    }
    done();
    if (!known) {
        // only "unreachable" (or "no longer known"): the change may have been confirmed from another
        // page or put back; this page does not know which
        what.textContent = c.summary || '';
        text.textContent = t('The router did not answer, so this page cannot tell whether the change was kept or put back.');
        hint.textContent = t('Unless it was confirmed from another page, the change was undone when its time ran out. This happens when an antivirus or VPN restarted, the Wi-Fi changed or the computer slept. Reload to see the router as it is now.');
        actions.replaceChildren(button(t('Reload'), { kind: 'primary', onclick: () => window.location.reload() }));
        return new Promise(() => {});
    }
    if (known === 'rollback_failed') {
        what.textContent = c.summary ? t('Not undone: %s.', c.summary.replace(/\.$/, '')) : '';
        text.textContent = t('Your change was not confirmed, and undoing it failed.');
        hint.textContent = t('The change may still be in place. Restore the last backup on the Backups page. If that fails too, restart the router.');
        // a reload: this page's wait never ends, so a later change must not find it still running
        actions.replaceChildren(button(t('Open Backups'), { kind: 'primary', onclick: () => { location.hash = '#/backups'; location.reload(); } }));
        return new Promise(() => {});
    }
    what.textContent = c.summary ? t('Undone: %s.', c.summary.replace(/\.$/, '')) : '';
    text.textContent = t('Your change was undone automatically.');
    // the likely causes, in plain words
    hint.textContent = t('Your browser could not reach the router in time, so the change was undone. This happens when an antivirus or VPN restarted, the Wi-Fi changed or the computer slept. Apply again.');
    actions.replaceChildren(button(t('Reload'), { kind: 'primary', onclick: () => window.location.reload() }));
    return new Promise(() => {});
}

/** a page opened (or reloaded) while its own change waits for the confirm: keep checking */
export async function resumePending() {
    try {
        const r = await api('changes/pending');
        if (r?.pending?.mine && r.pending.id) {
            await waitForConfirm({ id: r.pending.id, left: r.pending.left, summary: r.pending.summary,
                login: r.pending.login, failed_step: r.pending.failed_step, warning: r.pending.warning });
        }
    } catch (e) {
        // nothing to resume
    }
}
