/*
 * Updates: three rows never mixed (CalmWall, OPNsense minor, OPNsense major); OPNsense updates go
 * through CalmWall (backup, boot environment, Undo) or directly in OPNsense, with OPNsense's own check
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { badge, button, card, changeButton, confirmDialog, formatTime, icon, loading, notice, pageHeader } from 'cw/ui.js';
import { flash, refresh } from 'cw/flash.js';
import { openOpnsense } from 'cw/opnsense.js';
import { isSignedOut, signedOut } from 'cw/signedout.js';
import { STEPS, checkLine, elapsed, later, percent, stepOf } from 'cw/upgrade.js';
import { isViewOnly } from 'cw/mode.js';

const FIRMWARE_PAGE = '/ui/core/firmware#status';

/** said on this page, in the update dialogs and in the docs */
export const PRINCIPLE = () => t('If CalmWall stops working after an OPNsense update, your network keeps working. All CalmWall settings are normal OPNsense settings; only these pages may be unavailable until a CalmWall fix is installed or the update is undone.');

/** one line per notice, for Overview: never mixed */
export function noticeText(n) {
    const what = n.key === 'calmwall' ? t('CalmWall %s is available', n.version) : t('OPNsense %s is available', n.version);
    if (n.reminder) {
        return t('%s. It has been waiting for %s days and fixes security problems.', what, n.reminder);
    }
    return n.security ? t('%s. It fixes security problems.', what) : `${what}.`;
}

export async function answer(key, how) {
    await api('updates/answer', { key, how });
    await refresh();
}

/** the Health lines that fail since an update, as the router named them */
const lines = (last) => (last.problem_lines || []).join('; ') || t('see Health');

/** the Overview banner of an update with a problem, or null: it follows the latest verdict on the update */
export function updateProblem(st) {
    if (st?.status !== 'ok' || st.last?.result !== 'problem' || !st.undo) {
        return null;
    }
    return notice('warn', h('span', null, st.last.kind === 'opnsense'
        ? t('Since the update to OPNsense %s this does not work: %s.', st.last.installed, lines(st.last))
        : t('Since the update to CalmWall %s this does not work: %s.', st.last.to, lines(st.last)), ' '),
        h('a', { href: '#/updates', class: 'cw-link cw-update-problem' }, t('Undo update →')));
}

/** the Overview notices with Remind me later / Skip this version */
export function overviewNotices(st) {
    if (!st || st.status !== 'ok') {
        return [];
    }
    const out = [];
    for (const n of st.notices || []) {
        out.push(h('div', { class: `cw-notice cw-notice-${n.security ? 'warn' : 'info'} cw-update-notice`, 'data-update': n.key },
            h('span', { class: 'cw-update-notice-text' }, noticeText(n)),
            h('span', { class: 'cw-update-notice-actions' },
                h('a', { href: '#/updates', class: 'cw-link' }, t('View')),
                button(t('Remind me later'), { onclick: () => answer(n.key, 'later') }),
                button(t('Skip this version'), { onclick: () => answer(n.key, 'skip') }))));
    }
    return out;
}

/**
 * an OPNsense update for someone who cannot read its log: Download → Install → Restart → Check, a bar
 * that never goes back, the time so far and one plain line; the log is folded away under details
 */
function osProgress(job, settling, closable) {
    const names = { download: t('Download'), install: t('Install'), restart: t('Restart'), check: t('Check') };
    const items = Object.fromEntries(STEPS.map((s) => [s, h('li', { class: 'cw-progress-step', 'data-step': s },
        h('span', { class: 'cw-progress-mark', 'aria-hidden': 'true' }), h('span', null, names[s]))]));
    const fill = h('div', { class: 'cw-bar-fill' });
    const bar = h('div', { class: 'cw-bar cw-update-bar', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-label': t('Update progress') }, fill);
    const time = h('span', { class: 'cw-update-elapsed' });
    const line = h('div', { class: 'cw-update-line', 'aria-live': 'polite' });
    const log = h('pre', { class: 'cw-update-log' }, t('Starting…'));
    // opened after the restart: download, install and restart are behind it
    let step = settling ? 'check' : 'download';
    let stepSince = Date.now();
    let restartSince = 0;
    let wasAway = Boolean(settling);
    let check = settling;
    // the setup wizard would only show this progress again
    const close = closable ? button(t('Close'), { onclick: () => { location.hash = '#/overview'; } }) : null;
    let awaySince = 0;
    let pct = 0;
    const draw = () => {
        const now = Date.now();
        pct = step === 'done' ? 100 : percent(step, (now - stepSince) / 1000, pct);
        fill.style.cssText = `width: ${pct}%`;
        bar.setAttribute('aria-valuenow', String(pct));
        time.textContent = elapsed(now / 1000 - (job.started || now / 1000));
        const at = STEPS.indexOf(step === 'done' ? 'check' : step);
        STEPS.forEach((s, i) => {
            items[s].classList.toggle('is-done', step === 'done' || i < at);
            items[s].classList.toggle('is-current', step !== 'done' && i === at);
        });
        const restartMin = restartSince ? (now - restartSince) / 60000 : 0;
        line.replaceChildren(...(step === 'restart' && restartMin >= 20
            ? [h('strong', null, t('The router has not come back after 20 minutes.')), ' ',
                t('Look at the router\'s screen or console. If it does not start, the update can be undone: choose the boot environment from before the update when the router starts.')]
            : step === 'restart' && restartMin >= 10 ? [h('strong', null, t('Taking longer than usual. Do not turn off the power.'))]
                : step === 'restart' ? [h('strong', null, t('Do not turn off the router.')), ' ',
                    t('The router is restarting. Nothing to press — this page comes back by itself in 2–5 minutes.')]
                    : step === 'check' ? checkText(checkLine(check), close, Boolean(check))
                        : step === 'done' ? [t('Done.')] : [h('strong', null, t('Do not turn off the router.'))]));
    };
    const move = (next) => {
        const to = next === 'done' ? 'done' : later(step, next);
        if (to !== step) {
            step = to;
            stepSince = Date.now();
            restartSince = to === 'restart' ? stepSince : restartSince;
        }
        draw();
    };
    const timer = setInterval(draw, 1000);
    draw();
    return {
        el: [h('ol', { class: 'cw-progress-steps cw-update-steps' }, STEPS.map((s) => items[s])), bar,
            h('p', { class: 'cw-small cw-muted' }, t('Time so far:'), ' ', time), line,
            h('details', { class: 'cw-update-details' }, h('summary', null, t('Show details')), log)],
        log: (lines, reboot) => {
            awaySince = 0;
            if (lines.length) {
                log.textContent = lines.slice(-12).join('\n');
            }
            // the router answers again after it was away for its restart: the new version is checked
            move(wasAway ? 'check' : stepOf(lines, reboot));
        },
        // no answer: during the restart step that is the restart; while installing, the web server
        // may only be restarting for a moment; away for longer is the restart too
        away: () => {
            awaySince = awaySince || Date.now();
            if (step !== 'restart' && Date.now() - awaySince > 45000) {
                move('restart');
            }
            wasAway = wasAway || step === 'restart';
            draw();
        },
        settle: (s) => {
            if (s) {
                check = s;
                wasAway = true;
                move('check');
            }
        },
        done: () => { move('done'); clearInterval(timer); },
        stop: () => clearInterval(timer),
    };
}

/** the line of the Check step (checkLine); only the router's own boot time proves the restart */
function checkText(kind, close, restarted) {
    if (kind === 'long') {
        return [t('This takes longer than usual. The router works; you can leave this page. Health keeps watching.'), close && ' ', close];
    }
    // the update is installed by now: Health has not judged it yet, but nothing needs the router left alone
    return [h('p', { class: 'cw-ok-line' }, icon('check'), h('strong', null, restarted ? t('Update installed. The router has restarted and works.') : t('Update installed.'))),
        h('p', null, kind === 'almost' ? t('Almost done.')
            : t('CalmWall is checking that every setting came back as before. This takes a few minutes. You can use the internet and close this page.'))];
}

/** the progress of a running update: OPNsense's firmware log; an OPNsense update may restart the router */
export async function follow(el, job, st, { wizard = false } = {}) {
    const os = job.kind === 'opnsense';
    const log = h('pre', { class: 'cw-update-log', 'aria-live': 'polite' }, t('Starting…'));
    const title = os ? t('Updating OPNsense to %s…', job.to)
        : job.action === 'undo' ? t('Undoing the CalmWall update…') : t('Updating CalmWall to %s…', job.to);
    const status = h('p', { class: 'cw-muted cw-small' });
    const prog = os ? osProgress(job, st.settling, !wizard) : null;
    el.replaceChildren(card({ class: 'cw-form-section cw-update-progress' }, h('h2', null, title),
        ...(os ? prog.el : [h('p', null, t('This takes about a minute. Keep this page open; it reloads by itself.')), log, status])));
    const before = os ? st.installed.opnsense : st.installed.calmwall;
    for (let i = 0; i < 1800; i++) {
        await new Promise((r) => setTimeout(r, 2000));
        // a CalmWall update goes on: its end reloads the app onto the new version
        if (os && !el.isConnected) {
            prog.stop();
            return;
        }
        try {
            const p = await api('updates/progress', undefined, { timeout: 5000 });
            if (os) {
                prog.log(p.log || [], p.reboot);
            } else if (p.log?.length) {
                log.textContent = p.log.slice(-12).join('\n');
            }
            const now = await api('updates/status', undefined, { timeout: 10000 });
            prog?.settle(now.settling);
            if (now.status === 'ok' && !now.job && !now.busy) {
                if ((os ? now.installed.opnsense : now.installed.calmwall) !== before) {
                    prog?.done();
                    window.location.reload(); // the new (or old) pages
                    return;
                }
                prog?.stop();
                await refresh();
                return;
            }
        } catch (e) {
            if (isSignedOut()) {
                prog?.stop();
                // a restart ends the login: say why, then back to this page after the login
                signedOut({ force: true, title: t('The router restarted for the update'),
                    lead: [h('p', null, t('Sign in again. CalmWall then shows how the update went.'))], returnTo: location.hash });
                return;
            }
            // the GUI does not answer while packages are replaced or the router restarts
            if (os) {
                prog.away();
            } else {
                status.textContent = t('Waiting for the router…');
            }
        }
    }
    prog?.stop();
}

/**
 * OPNsense's update check (up to 2 minutes, longer on a slow line) with a sign of life: a spinner,
 * the time so far and OPNsense's own current step; returns the check's answer
 */
export async function runCheck(into) {
    const started = Date.now();
    const time = h('span', { class: 'cw-update-elapsed' }, '0:00');
    const now = h('span', { class: 'cw-block cw-small cw-muted cw-check-step' });
    into.replaceChildren(h('p', { class: 'cw-checking', role: 'status' }, h('span', { class: 'cw-spinner', 'aria-hidden': 'true' }),
        h('span', null, t('Checking for updates — this can take up to 2 minutes'), ' · ', time, now)));
    const tick = setInterval(() => { time.textContent = elapsed((Date.now() - started) / 1000); }, 1000);
    const poll = setInterval(async () => {
        const p = await api('updates/progress', undefined, { timeout: 5000 }).catch(() => null);
        const last = p?.log?.length ? p.log[p.log.length - 1] : '';
        if (last) {
            now.textContent = last;
        }
    }, 2000);
    try {
        return await api('updates/check', {}, { timeout: 900000 }).catch(() => ({ status: 'failed' }));
    } finally {
        clearInterval(tick);
        clearInterval(poll);
        into.replaceChildren();
    }
}

async function installCalmWall(row) {
    const body = h('div', null,
        h('p', null, t('CalmWall %s replaces %s.', row.version, row.current)),
        h('p', null, t('Before the update CalmWall makes a backup of all settings, keeps a copy of the installed version and, where possible, a ZFS boot environment. After the update Health runs.')),
        // View only has no Undo
        isViewOnly() ? null : h('p', null, t('You can undo the update afterwards.')),
        h('p', { class: 'cw-muted cw-small' }, t('Your networks keep working during the update. The update comes from the CalmWall package repository.')));
    if (!(await confirmDialog(t('Update CalmWall to %s?', row.version), body, t('Update CalmWall')))) {
        return;
    }
    const r = await api('updates/install', {});
    if (r.status !== 'ok') {
        flash('error', r.message || t('The update could not start.'));
        await refresh();
        return;
    }
    await follow(document.querySelector('.cw-updates-main') || document.body, r.job, await api('updates/status'));
}

async function undoCalmWall(st) {
    const body = h('div', null,
        h('p', null, t('CalmWall %s comes back, with the settings from before the update (the backup "Before the update to CalmWall %s").', st.last.from, st.last.to)),
        h('p', { class: 'cw-muted cw-small' }, t('Changes you made after the update are undone too. Your networks keep working.')));
    if (!(await confirmDialog(t('Undo the CalmWall update?'), body, t('Undo update'), 'danger'))) {
        return;
    }
    const r = await api('updates/undo', {});
    if (r.status !== 'ok') {
        flash('error', r.message || t('The update could not be undone.'));
        await refresh();
        return;
    }
    await follow(document.querySelector('.cw-updates-main') || document.body, r.job, st);
}

/** a typed confirmation of a version number (major warning, Undo of an OPNsense update) */
export function typedConfirm(version, id) {
    const typed = h('input', { type: 'text', autocomplete: 'off', spellcheck: 'false', class: 'cw-confirm-input', id });
    const label = h('label', { class: 'cw-confirm-label', for: id }, t('Type %s to continue:', version));
    const gate = (enable) => typed.addEventListener('input', () => enable(typed.value.trim() === version));
    return { field: [label, typed], gate, value: () => typed.value };
}

/**
 * OPNsense's update through CalmWall: backup + boot environment, Health, Undo;
 * into: where the progress shows (the setup wizard has its own page)
 */
export async function updateThroughCalmWall(row, st, into = document.querySelector('.cw-updates-main') || document.body, started = () => {}, { wizard = false } = {}) {
    const body = h('div', null,
        row.compat === 'issue' ? notice('warn', t('Known issue with CalmWall: %s', row.issue)) : null,
        h('p', null, t('OPNsense %s replaces %s. The update runs in OPNsense, with packages from OPNsense\'s own servers.', row.version, row.current)),
        h('p', null, t('Before the update CalmWall makes a backup and a ZFS boot environment (the whole system as it is now). After the update Health runs, and you can undo the update.')),
        row.reboot ? h('p', null, t('The router restarts during this update (a few minutes without internet).')) : null,
        h('p', { class: 'cw-muted cw-small' }, PRINCIPLE()));
    if (!(await confirmDialog(t('Update to OPNsense %s through CalmWall?', row.version), body, t('Update OPNsense')))) {
        return;
    }
    started();
    const r = await api('updates/install_opnsense', { key: row.key }, { timeout: 300000 });
    if (r.status !== 'ok') {
        flash('error', r.message || t('The update could not start.'));
        await refresh();
        return;
    }
    await follow(into, r.job, st, { wizard });
}

/** Undo of an OPNsense update: the boot environment from before it, and a restart */
async function undoOpnsense(st) {
    const last = st.last;
    const confirm = typedConfirm(last.installed, 'cw-undo-os-confirm');
    const changes = st.changes_since || [];
    const body = h('div', null,
        h('p', null, t('Undo returns the whole router to the moment before the update — including settings you changed after the update, and the router login of that time (users, passwords, two-step login). Your current settings are saved as a backup first, so you can look at them later.')),
        h('p', null, t('The router restarts with OPNsense %s (a few minutes without internet).', last.from)),
        changes.length
            ? [h('p', null, t('CalmWall changes made since the update, which will be undone:')),
                h('ul', { class: 'cw-consequences' }, changes.map((c) => h('li', null, `${formatTime(c.time)} · ${c.message}`)))]
            : h('p', { class: 'cw-muted' }, t('No CalmWall changes were made since the update.')),
        ...confirm.field);
    if (!(await confirmDialog(t('Undo the update to OPNsense %s?', last.installed), body, t('Undo update'), 'danger', { gate: confirm.gate }))) {
        return;
    }
    const r = await api('updates/undo', {}, { timeout: 300000 });
    if (r.status !== 'ok') {
        flash('error', r.message || t('The update could not be undone.'));
        await refresh();
        return;
    }
    const main = document.querySelector('.cw-updates-main') || document.body;
    const status = h('p', { class: 'cw-muted cw-small' }, t('Waiting for the router…'));
    main.replaceChildren(card({ class: 'cw-form-section' },
        h('h2', null, t('The router restarts with OPNsense %s…', r.from)),
        h('p', null, t('This takes a few minutes. Keep this page open; it reloads by itself.')), status));
    await new Promise((res) => setTimeout(res, 20000));
    for (let i = 0; i < 600; i++) {
        try {
            const now = await api('updates/status', undefined, { timeout: 5000 });
            if (now.status === 'ok' && now.installed.opnsense === r.from) {
                window.location.reload();
                return;
            }
        } catch (e) {
            // restarting
        }
        await new Promise((res) => setTimeout(res, 3000));
    }
}

/** OPNsense updates directly in OPNsense; not tested major = warning + typed confirm (4) */
async function updateInOpnsense(row) {
    if (row.key === 'major' && row.compat !== 'tested') {
        const confirm = typedConfirm(row.version, 'cw-major-confirm');
        const body = h('div', null,
            notice('warn', t('CalmWall may stop working until it is updated for %s. We recommend waiting.', row.version)),
            h('p', null, PRINCIPLE()), ...confirm.field);
        const ok = await confirmDialog(t('Update to OPNsense %s anyway?', row.version), body, t('Continue in OPNsense'), 'danger', { gate: confirm.gate });
        if (!ok) {
            return;
        }
    }
    await openOpnsense(null, FIRMWARE_PAGE);
}

/* the CalmWall row without an update: "up to date" only after a verified catalogue from its own server */
export function calmwallUpToDate(st) {
    const repo = st.repository || {};
    if (repo.state === 'none') {
        return t('Updates for CalmWall come with a new package.');
    }
    if (repo.state !== 'ok' || repo.verify === 'failed') {
        return t('Not known: the list of CalmWall updates could not be verified. See Health.');
    }
    if (st.problem) {
        return t('Not known: the last check did not work.');
    }
    if (repo.verify === 'ok') {
        return t('CalmWall is up to date (%s). Checked %s.', st.installed.calmwall, formatTime(repo.ok_at));
    }
    if (repo.verify === 'unreachable') {
        return repo.ok_at ? t('Not known: CalmWall\'s update server could not be reached since %s.', formatTime(repo.ok_at))
            : t('Not checked yet: CalmWall\'s update server has not answered so far. It is checked again automatically.');
    }
    return t('Not checked yet.');
}

/** OPNsense clears its check when it installs: the header's last check came before that install */
function notChecked(st) {
    return st.last?.kind === 'opnsense' && Number(st.last.time) >= Number(st.last_check)
        ? t('Not checked since the update on %s. Press Check now.', formatTime(st.last.time)) : t('Not checked yet.');
}

function rowCard(key, row, st) {
    const titles = { calmwall: t('CalmWall'), minor: t('OPNsense update'), major: t('OPNsense major version') };
    const head = h('div', { class: 'cw-card-head' }, h('h2', null, titles[key]));
    if (!row) {
        const text = key === 'calmwall' ? calmwallUpToDate(st)
            : key === 'minor' ? (st.problem ? t('Not known: the last check did not work.') : st.checked ? t('OPNsense is up to date (%s).', st.installed.opnsense) : notChecked(st))
                : (st.problem ? t('Not known: the last check did not work.') : st.checked ? t('No new OPNsense major version.') : notChecked(st));
        return card({ class: 'cw-form-section cw-update-row', 'data-row': key }, head, h('p', { class: 'cw-muted' }, text));
    }
    const badges = [];
    if (key === 'calmwall') {
        badges.push(badge(row.patch ? t('Fix') : t('New features'), row.patch ? 'grey' : 'blue'));
    }
    if (row.security) {
        badges.push(badge(t('Security fixes'), 'error'));
    }
    if (key === 'major') {
        badges.push(row.compat === 'tested' ? badge(t('Tested with CalmWall ✓'), 'green') : badge(t('Not tested with CalmWall yet'), 'amber'));
    }
    if (row.skipped) {
        badges.push(badge(t('Skipped'), 'grey'));
    }
    const body = [
        h('p', null, h('strong', null, key === 'calmwall' ? `CalmWall ${row.version}` : `OPNsense ${row.version}`), ' ',
            h('span', { class: 'cw-muted' }, t('(installed: %s)', row.current)), ' ', ...badges),
    ];
    if (row.compat === 'issue') {
        body.push(notice('warn', t('Known issue with CalmWall: %s', row.issue)));
    }
    if (key === 'calmwall') {
        if (row.notes?.length) {
            body.push(h('p', { class: 'cw-small' }, t("What's new:")), h('ul', { class: 'cw-consequences' }, row.notes.map((n) => h('li', null, n))));
        }
        // no button for an install the router would refuse
        body.push(!row.through_calmwall
            ? h('p', { class: 'cw-muted' }, t('Cannot be installed: %s', row.why_not))
            : h('div', { class: 'cw-form-actions' },
                button(t('Update CalmWall'), { kind: 'primary', disabled: st.busy, onclick: () => installCalmWall(row) })));
    } else {
        if (key === 'major' && row.compat !== 'tested') {
            body.push(h('p', { class: 'cw-small' }, t('CalmWall may stop working until it is updated for %s. We recommend waiting.', row.version)));
        }
        if (row.security_note) {
            body.push(h('p', { class: 'cw-small' }, t('From the OPNsense release notes: %s', row.security_note)));
        }
        body.push(h('p', { class: 'cw-muted cw-small' },
            row.reboot ? t('The router restarts during this update (a few minutes without internet).') : '',
            ' ', isViewOnly() ? t('In View only CalmWall does not update OPNsense. Update it in OPNsense itself.')
                : row.through_calmwall
                    ? t('Through CalmWall: a backup and a boot environment first, Health after, and Undo update. Packages come from OPNsense\'s own servers.')
                    : row.why_not));
        body.push(h('div', { class: 'cw-form-actions' },
            row.through_calmwall ? changeButton(t('Update through CalmWall'), { kind: 'primary', disabled: st.busy, onclick: () => updateThroughCalmWall(row, st) }) : null,
            button(t('Update in OPNsense'), { disabled: st.busy, onclick: () => updateInOpnsense(row) }),
            row.skipped ? null : changeButton(t('Skip this version'), { onclick: () => answer(key, 'skip') })));
    }
    return card({ class: 'cw-form-section cw-update-row', 'data-row': key }, head, ...body);
}

/** how the last OPNsense update through CalmWall went, in one line: [text, notice kind] */
function osResult(last) {
    // "no new problem" only when Health could read the router after the update
    const noNew = last.health_read === false ? t('Health could not check the router after the update: open Health.') : t('Health found no new problem.');
    return {
        installed: [`${t('OPNsense was updated from %s to %s on %s.', last.from, last.installed, formatTime(last.time))} ${noNew}`,
            last.health_read === false ? 'warn' : 'success'],
        checking: [t('OPNsense was updated from %s to %s. Health looks at the router once more in a minute.', last.from, last.installed), 'info'],
        problem: [t('OPNsense was updated from %s to %s, but since the update this does not work: %s. Open Health, or undo the update.', last.from, last.installed, lines(last)), 'warn'],
        failed: [`${t('The update did not finish: OPNsense %s is still installed.', last.installed)} ${(last.new_fails || []).length
            ? t('Health found a new problem: open Health.') : noNew} ${t('Check for updates and try again, or update in OPNsense: System › Firmware › Updates.')}`, 'error'],
        undone: [t('The update to OPNsense %s was undone.', last.installed || last.to), 'info'],
    }[last.result];
}

/** the wizard after the restart of an OPNsense update: how it went (the sign-in returns there) */
export function osUpdateResult(st) {
    const last = st?.last;
    if (last?.kind !== 'opnsense' || last.result === 'undone' || Date.now() / 1000 - last.time > 86400) {
        return null;
    }
    const [text, kind] = osResult(last);
    return notice(kind, h('span', { class: 'cw-update-result' }, text));
}

function lastCard(st) {
    const last = st.last;
    if (last?.kind === 'opnsense') {
        const os = osResult(last);
        return os ? h('div', { class: 'cw-update-last' }, notice(os[1], h('span', null, os[0], ' '),
            st.undo ? button(t('Undo update'), { kind: last.result === 'problem' ? 'primary' : '', onclick: () => undoOpnsense(st) }) : null)) : null;
    }
    if (!last || last.kind !== 'calmwall') {
        return null;
    }
    const texts = {
        installed: t('CalmWall %s was installed on %s.', last.to, formatTime(last.time)),
        checking: t('CalmWall %s was installed. Health looks at the router once more in a minute.', last.to),
        problem: t('Since the update to CalmWall %s this does not work: %s.', last.to, lines(last)),
        failed: t('CalmWall %s could not be installed. CalmWall %s is still installed.', last.to, last.from),
        undone: t('The update to CalmWall %s was undone.', last.to),
        undo_failed: t('The update to CalmWall %s could not be undone completely. Open Backups and restore "Before the update to CalmWall %s".', last.to, last.to),
    };
    const kind = { installed: 'success', checking: 'info', problem: 'warn', failed: 'error', undone: 'info', undo_failed: 'error' }[last.result] || 'info';
    return h('div', { class: 'cw-update-last' }, notice(kind,
        h('span', null, texts[last.result] || '', ' '),
        st.undo ? button(t('Undo update'), { kind: last.result === 'problem' ? 'primary' : '', onclick: () => undoCalmWall(st) }) : null));
}

// where CalmWall's own updates come from, with the key's fingerprint to compare with calmwall.org
export function repositoryCard(repo) {
    const head = h('h2', null, t('Where CalmWall updates come from'));
    if (!repo || repo.state === 'none') {
        return card({ class: 'cw-form-section cw-update-repository', 'data-state': 'none' }, head,
            h('p', { class: 'cw-muted' }, t('Updates for CalmWall come with a new package.')));
    }
    return card({ class: 'cw-form-section cw-update-repository', 'data-state': repo.state }, head,
        repo.state === 'ok' ? null : notice('error', t('CalmWall updates cannot be verified, so none is installed. See Health.')),
        // true only while the settings are the shipped ones
        repo.state === 'changed' ? null : h('p', null, t('CalmWall installs its updates only from its signed repository:'), ' ', h('code', null, repo.url)),
        h('p', null, t('Fingerprint of the CalmWall key:')),
        h('pre', { class: 'cw-fingerprint' }, (repo.fingerprint || []).join('\n')),
        repo.spare?.length ? h('p', null, t('Fingerprint of the spare key (used only if the CalmWall key is ever lost):')) : null,
        repo.spare?.length ? h('pre', { class: 'cw-fingerprint cw-fingerprint-spare' }, repo.spare.join('\n')) : null,
        h('p', { class: 'cw-muted cw-small' }, t('Compare it with the fingerprint on calmwall.org.')));
}

function settingsCard(st) {
    const mode = st.settings?.mode || 'ask';
    const hour = Number(st.settings?.hour ?? 3);
    const radio = (value, label, help) => h('label', { class: 'cw-radio-row' },
        h('input', { type: 'radio', name: 'cw-update-mode', value, checked: mode === value }),
        h('span', null, h('strong', null, label), h('span', { class: 'cw-muted cw-small cw-block' }, help)));
    const hours = h('select', { id: 'cw-update-hour' }, Array.from({ length: 24 }, (_, i) =>
        h('option', { value: String(i), selected: i === hour }, `${String(i).padStart(2, '0')}:00`)));
    const save = button(t('Save'), {
        onclick: async () => {
            const chosen = document.querySelector('input[name="cw-update-mode"]:checked')?.value || 'ask';
            const r = await api('updates/settings', { mode: chosen, hour: hours.value });
            flash(r.status === 'ok' ? 'success' : 'error', r.status === 'ok' ? t('Update settings saved.') : (r.message || t('Not saved.')));
            await refresh();
        },
    });
    return card({ class: 'cw-form-section cw-update-settings' },
        h('h2', null, t('CalmWall fixes')),
        radio('ask', t('Ask me first'), t('You see a notice and install with a button.')),
        radio('auto', t('Install fixes automatically at night'), t('Only fixes (for example 0.4.0 → 0.4.1). New features and OPNsense updates always wait for you.')),
        h('div', { class: 'cw-inline-field' }, h('label', { for: 'cw-update-hour' }, t('Time of the night check')), hours),
        h('p', { class: 'cw-muted cw-small' }, t('Every day at this time the router asks OPNsense and the CalmWall repository whether updates are available.')),
        h('div', { class: 'cw-form-actions' }, save));
}

export async function render(el) {
    el.replaceChildren(loading());
    const st = await api('updates/status');
    if (st.status !== 'ok') {
        el.replaceChildren(notice('error', st.message || t('Updates could not be loaded.')));
        return;
    }
    const main = h('div', { class: 'cw-updates-main' });
    const checking = h('div', { 'aria-live': 'polite' });
    const checkNow = button(t('Check now'), {
        disabled: st.busy || Boolean(st.job),
        onclick: async () => {
            checkNow.disabled = true;
            const r = await runCheck(checking);
            if (r.status !== 'ok') {
                flash('error', r.message || t('The check did not work.'));
            }
            await refresh();
        },
    });
    const lastOk = st.last_ok_check ? t('Last successful check: %s', formatTime(st.last_ok_check)) : t('No check has worked yet.');
    el.replaceChildren(...[
        pageHeader(t('Updates'), PRINCIPLE(), checkNow),
        h('p', { class: 'cw-small cw-update-versions' }, t('Installed: CalmWall %s · OPNsense %s', st.installed.calmwall, st.installed.opnsense), ' · ',
            h('span', { class: 'cw-muted' }, st.problem || !st.last_check ? lastOk : t('Last checked: %s', formatTime(st.last_check)))),
        checking,
        !st.last_check ? h('p', { class: 'cw-muted cw-small' }, t('Not checked yet. The router checks every night at %s.', `${String(st.settings?.hour ?? 3).padStart(2, '0')}:00`)) : null,
        // a failed check never reads as "up to date": what failed, what to check, when it last worked
        st.problem ? notice('warn', h('strong', null, t('Could not check for updates.')), ' ', st.problem, ' ',
            t('Check that the router\'s internet connection and website names work (Health), then press Check now.'), ' ', lastOk) : null,
        st.test ? notice('error', t('Test data: a CalmWall test switch is on.')) : null,
        main,
    ].filter(Boolean));
    if (st.job) {
        await follow(main, st.job, st);
        return;
    }
    // View only: CalmWall's own update and OPNsense's updates to do in OPNsense; no Undo, no settings
    main.replaceChildren(...[
        isViewOnly() ? null : lastCard(st),
        rowCard('calmwall', st.rows.calmwall, st),
        rowCard('minor', st.rows.minor, st),
        rowCard('major', st.rows.major, st),
        repositoryCard(st.repository),
        isViewOnly() ? null : settingsCard(st),
    ].filter(Boolean));
}
