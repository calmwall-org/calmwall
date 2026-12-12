/*
 * The Protection job's window: a change of Active Protection runs on the router (ids/apply) and
 * this window follows it with ids/job until the result, which stays until OK. Closing the page
 * is fine: the job continues, and its window comes back when CalmWall opens again.
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { button } from 'cw/ui.js';
import { closeApplying } from 'cw/applying.js';
import { refresh } from 'cw/flash.js';

const EVERY = 3000;
const TRY = 8000;
const QUIET = 60 * 1000; // no answer this long: say that it continues on the router
const GIVE_UP = 15 * 60 * 1000;
let active = null;

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const nonce = () => Array.from(crypto.getRandomValues(new Uint8Array(12)), (b) => b.toString(16).padStart(2, '0')).join('');

/** plain: a queued Stop, Pause, Restore, Resume or Off, without Active Protection's steps */
function open(title, plain = false) {
    closeApplying(); // this window takes over
    const step = (text) => h('li', { class: 'cw-progress-step' }, h('span', { class: 'cw-progress-mark', 'aria-hidden': 'true' }), h('span', null, text));
    const steps = [step(t('Saving the changes')), step(t('Restarting Active Protection — usually up to 3 minutes. The first start downloads the protection rules; this can take up to 12 minutes.')), step(t('Checking that it works'))];
    const note = h('p', { class: 'cw-small cw-muted' }, t('You can close this page: it continues on the router.'));
    const status = h('p', { class: 'cw-small cw-muted', hidden: true });
    const result = h('div', { class: 'cw-progress-result', hidden: true });
    const actions = h('div', { class: 'cw-modal-actions' });
    const box = h('div', { class: 'cw-modal cw-ids-progress', role: 'alertdialog', 'aria-live': 'polite', 'aria-label': title },
        h('h2', null, title), plain ? null : h('ol', { class: 'cw-progress-steps' }, steps),
        plain ? null : h('p', null, t('Your internet keeps working.')), note, status, result, actions);
    // its own class: page navigation removes dialogs, never this one
    const overlay = h('div', { class: 'cw-confirm-overlay cw-modal-overlay-keep' }, box);
    document.body.append(overlay);
    return {
        at(n) {
            steps.forEach((s, i) => { s.className = `cw-progress-step${i < n ? ' is-done' : i === n ? ' is-current' : ''}`; });
        },
        say(line) {
            status.hidden = !line;
            status.textContent = line || '';
        },
        steps(text) {
            steps[1].lastChild.textContent = text;
        },
        /** the result with one OK; resolves when it is pressed. earlier: other changes of the page were applied */
        finish(view, earlier = false) {
            this.at(view.tone === 'green' ? steps.length : 2);
            note.hidden = true;
            this.say('');
            result.hidden = false;
            result.className = `cw-progress-result is-${view.tone}`;
            const others = earlier && view.tone !== 'green' ? t('The other changes on this page were applied.') : '';
            result.replaceChildren(...[view.text, others, view.reason, view.now].filter(Boolean).map((l) => h('p', null, l)));
            return new Promise((resolve) => {
                actions.replaceChildren(button(t('OK'), { kind: 'primary', onclick: () => { overlay.remove(); resolve(); } }));
                actions.querySelector('button')?.focus();
            });
        },
        close() { overlay.remove(); },
    };
}

/** asks the router until the job ends; never posts it again */
async function follow(win, id) {
    const start = Date.now();
    let lastAnswer = Date.now();
    while (true) {
        let r = null;
        try {
            r = await api('ids/job', undefined, { timeout: TRY });
        } catch (e) {
            r = null;
        }
        const job = r?.job;
        if (job && (!id || job.id === id)) {
            lastAnswer = Date.now();
            win.say('');
            if (!job.running) {
                return job;
            }
            win.at(job.state === 'restoring' ? 1 : job.step);
            if (job.state === 'restoring') {
                win.steps(t('Putting the previous settings back'));
            }
        } else if (Date.now() - lastAnswer > QUIET) {
            win.say(Date.now() - start > GIVE_UP ? t('Open CalmWall again later to see the result.')
                : t('The router does not answer yet. The change continues on the router.'));
            if (Date.now() - start > GIVE_UP) {
                return null;
            }
        }
        await sleep(EVERY);
    }
}

async function show(win, job, earlier = false) {
    if (!job) {
        return;
    }
    if (job.kind === 'follow' && job.state === 'applied') {
        win.close();
        return;
    }
    await win.finish(job, earlier);
    try {
        await api('ids/job_seen', { id: job.id });
    } catch (e) {
        // a view-only login: the window closes on this page only
    }
    refresh();
}

/**
 * path: ids/apply, ids/try_block, ids/allow or ids/unallow. Resolves once the router answered the
 * start; the window then follows the job. earlier: the bar applied other blocks before it.
 */
export async function runJob(path, body, earlier = false) {
    let r;
    try {
        r = await api(path, { ...body, nonce: nonce() });
    } catch (e) {
        return { ok: false, message: e.message };
    }
    if (r.status !== 'ok' || !r.job) {
        return { ok: false, message: r.message || t('The change could not be applied.') };
    }
    if (active) {
        return { ok: true };
    }
    const win = open(t('Applying Active Protection'));
    active = win;
    try {
        win.at(r.job.step);
        await show(win, await follow(win, r.job.id), earlier);
    } finally {
        active = null;
    }
    return { ok: true };
}

/** Off, Stop, Pause, Restore and Resume wait while another change is being applied */
export async function followQueued(message) {
    const win = open(message, true);
    win.say(t('This is done when the change being applied now has finished. That can take up to 10 minutes.'));
    const end = Date.now() + GIVE_UP;
    while (Date.now() < end) {
        await sleep(EVERY);
        try {
            const r = await api('ids/job', undefined, { timeout: TRY });
            // a failed read is no answer, never "done"
            if (r?.status === 'ok' && r.queued && !r.queued.off && !r.queued.protection) {
                break;
            }
        } catch (e) {
            // ask again
        }
    }
    win.close();
    await refresh();
}

/** after a confirmed change: Suricata's part runs now as a job; its window only when it takes time */
export async function followAfterConfirm() {
    if (active) {
        return;
    }
    let r = null;
    try {
        r = await api('ids/job', undefined, { timeout: TRY });
    } catch (e) {
        return;
    }
    if (!r?.job?.running) {
        return;
    }
    const win = open(t('Starting Active Protection'));
    active = win;
    try {
        await show(win, await follow(win, r.job.id));
    } finally {
        active = null;
    }
}

/** CalmWall opened: a running job shows its window again, a result not read yet shows with OK */
export async function resumeIdsProgress() {
    if (active) {
        return;
    }
    let r = null;
    try {
        r = await api('ids/job');
    } catch (e) {
        return;
    }
    const job = r?.job;
    if (job && (job.running || !job.seen)) {
        const win = open(job.kind === 'follow' ? t('Starting Active Protection') : t('Applying Active Protection'));
        active = win;
        try {
            await show(win, job.running ? await follow(win, job.id) : job);
        } finally {
            active = null;
        }
    }
    if (r?.queued && (r.queued.off || r.queued.protection)) {
        await followQueued(t('Applying the change'));
    }
}
