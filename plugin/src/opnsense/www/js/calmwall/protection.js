/*
 * Emergency stop (all networks) and pause internet (one network).
 * The stop is a calm button at the bottom of the sidebar; while it is active a red banner on
 * every page says since when, with Restore.
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { beforeAction } from 'cw/unsaved.js';
import { api } from 'cw/api.js';
import { button, confirmDialog, formatTime, icon } from 'cw/ui.js';
import { flash, refresh } from 'cw/flash.js';
import { flashApplied } from 'cw/ended.js';
import { followQueued } from 'cw/ids_progress.js';

export async function status() {
    try {
        return await api('protection/status');
    } catch (e) {
        // not known: never drawn as "no stop"
        return { unknown: true, stop: { active: false }, paused: [] };
    }
}

// say what the button is for, in the sidebar and in the confirm
const WHEN = () => t('Use it if you think something is wrong — a virus, a strange device, unusual traffic.');

/**
 * okText null: the page's red banner says it. ask: the reload would discard changes not applied
 * yet, so ask first; Stop and Pause never wait for that question.
 */
async function run(path, body, okText, ask = false) {
    if (ask && !(await beforeAction())) {
        return;
    }
    try {
        const r = await api(path, body);
        if (r.status === 'queued') {
            // done when the change that runs now ends: followed, never shown as an error
            await followQueued(t('Applying the change'));
            return;
        }
        flashApplied(r, okText);
    } catch (e) {
        flash('error', e.message);
    }
    await refresh();
}

export async function stopInternet() {
    const body = h('div', null,
        h('p', null, WHEN()),
        h('p', null, t('Devices in all networks lose the internet right away.')),
        h('ul', { class: 'cw-consequences' },
            h('li', null, t('The router, its admin page, DHCP and DNS keep working.')),
            h('li', null, t('Devices still reach the networks they may reach today.')),
            h('li', null, t('Restore brings the internet back with one click.'))));
    if (await confirmDialog(t('Block the internet for all networks?'), body, t('Stop internet'), 'danger')) {
        await run('protection/stop', {}, t('The internet is blocked for all networks.'));
    }
}

export function restoreInternet() {
    return run('protection/restore', {}, t('The internet is back for all networks.'), true);
}

export async function setPaused(uuid, name, paused) {
    if (paused) {
        const body = h('p', null, t('Devices in "%s" lose the internet until you resume it. The router and the local networks keep working.', name));
        if (!(await confirmDialog(t('Pause the internet for "%s"?', name), body, t('Pause internet')))) {
            return false;
        }
    }
    // turning the internet off is never shown as a green success: the network page and the cards
    // show the red "paused" state instead
    await run(`protection/pause/${encodeURIComponent(uuid)}`, { paused: paused ? '1' : '0' },
        paused ? null : t('Internet is back for "%s".', name), !paused);
    return true;
}

/** red banner on the page of a paused network, with Resume */
export function pausedBanner(net, uuid) {
    if (!net?.paused) {
        return null;
    }
    const resume = button(t('Resume'), { kind: 'primary', onclick: () => { resume.disabled = true; setPaused(uuid, net.name, false); } });
    return h('div', { class: 'cw-stop-banner cw-paused-banner', role: 'alert' },
        h('span', null, net.paused_since
            ? t('Internet is paused for this network since %s.', formatTime(Number(net.paused_since)))
            : t('Internet is paused for this network.')),
        resume);
}

/** red banner on every page while the stop is active */
/** Stop, Restore, Pause or Resume saved, waiting for the engine: the same words for all of them */
const queuedLine = () => h('div', { class: 'cw-notice cw-notice-info cw-stop-queued', role: 'status' },
    t('Emergency stop, Pause or Resume: done as soon as the change that is running now ends.'));

export function stopBanner(state) {
    if (state?.unknown) {
        return h('div', { class: 'cw-notice cw-notice-warn cw-stop-unknown', role: 'alert' },
            h('span', null, t('Whether the Emergency stop is on could not be read.')), ' ',
            button(t('Retry'), { onclick: () => refresh() }));
    }
    if (!state?.stop?.active) {
        return state?.stop?.queued ? queuedLine() : null;
    }
    const restore = button(t('Restore'), { kind: 'primary', onclick: () => { restore.disabled = true; restoreInternet(); } });
    return h('div', { class: 'cw-stop-banner', role: 'alert' },
        h('span', null, state.stop.since ? t('Internet is blocked for all networks since %s.', formatTime(state.stop.since))
            : t('Internet is blocked for all networks.')),
        state.stop.queued ? queuedLine() : null,
        restore);
}

/** sidebar button: Emergency stop, or Restore internet while stopped */
export function stopButton(state) {
    const active = Boolean(state?.stop?.active);
    const b = h('button', {
        type: 'button', class: `cw-stop-button ${active ? 'is-active' : ''}`,
        onclick: () => (active ? restoreInternet() : stopInternet()),
    }, active ? t('Restore internet') : t('Emergency stop'));
    if (active) {
        return b;
    }
    // a click toggle, not a hover tooltip: works on phones too
    const help = h('div', { class: 'cw-stop-help', id: 'cw-stop-help', hidden: true },
        `${WHEN()} ${t('The internet is cut for every device; this page, DNS and your local networks keep working. Press Restore internet when you are done.')}`);
    const info = h('button', {
        type: 'button', class: 'cw-info-button', 'aria-label': t('What does Emergency stop do?'),
        'aria-expanded': 'false', 'aria-controls': 'cw-stop-help',
        onclick: () => {
            help.hidden = !help.hidden;
            info.setAttribute('aria-expanded', String(!help.hidden));
        },
    }, icon('info'));
    return h('div', { class: 'cw-stop' }, b,
        h('div', { class: 'cw-stop-note' }, h('span', null, t('Blocks the internet for all networks at once')), info),
        help);
}
