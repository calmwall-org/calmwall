/*
 * Backups ("Backups" for beginners) and "Undo last change".
 * CalmWall makes a backup before every change; Restore brings back the whole router
 * configuration of that moment. The emergency stop and paused networks stay as they are now.
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { badge, button, card, confirmDialog, formatTime, loading, notice, pageHeader } from 'cw/ui.js';
import { flash, refresh } from 'cw/flash.js';
import { formatBytes } from 'cw/charts.js';

const KIND = {
    auto: () => t('Automatic'),
    manual: () => t('Manual'),
    update: () => t('Before an update'),
};

/** what a restore changes, in plain words, plus what it always means */
function previewBody(intro, steps, time) {
    return h('div', { class: 'cw-restore-preview' },
        intro ? h('p', null, intro) : null,
        steps.length
            ? h('ul', { class: 'cw-consequences' }, steps.map((s) => h('li', null, s)))
            : h('p', { class: 'cw-muted' }, t('No CalmWall network or exception changes.')),
        h('p', { class: 'cw-muted cw-small' },
            t('The whole router configuration of %s comes back, including changes made in OPNsense itself since then (for example rules added by hand).', formatTime(time)),
            ' ', t('The emergency stop and paused networks stay as they are now.')));
}

/** a restore runs for a few seconds; the page shows that instead of looking frozen */
async function runRestore(path, okText) {
    const busy = h('div', { class: 'cw-modal-overlay cw-busy' }, h('div', { class: 'cw-modal', role: 'status' },
        h('p', null, t('Restoring… this takes a few seconds. Keep this page open.'))));
    document.body.append(busy);
    try {
        const r = await api(path, {});
        if (r.status === 'ok') {
            // what was undone, in plain words
            flash('success', `${okText || `${r.summary}.`} ${r.steps?.length ? r.steps.join('. ') + '.' : ''}`.trim());
        } else {
            flash('error', r.status === 'busy' ? (r.message || t('Another change is being applied right now. Try again in a moment.'))
                : (r.message || t('The backup could not be restored.')));
        }
    } catch (e) {
        flash('error', e.message);
    } finally {
        busy.remove();
    }
    await refresh();
}

/** "Undo last change" (Overview card and this page) */
export async function undoLastChange() {
    const p = await api('changes/undo_preview');
    const last = (await api('changes/last')).last;
    if (p.status !== 'ok' || !last) {
        flash('error', p.message || t('There is no change to undo.'));
        await refresh();
        return;
    }
    const body = previewBody(t('Last change: %s (%s).', last.summary, formatTime(last.time)), p.steps, last.time);
    if (await confirmDialog(t('Undo the last change?'), body, t('Undo'))) {
        await runRestore('changes/undo', null);
    }
}

async function restore(b) {
    const p = await api(`snapshots/preview/${encodeURIComponent(b.id)}`);
    if (p.status !== 'ok') {
        flash('error', p.message);
        await refresh();
        return;
    }
    const body = previewBody(b.title, p.steps, b.time);
    if (await confirmDialog(t('Restore the backup of %s?', formatTime(b.time)), body, t('Restore'), 'danger')) {
        await runRestore(`snapshots/restore/${encodeURIComponent(b.id)}`, t('The backup of %s was restored.', formatTime(b.time)));
    }
}

/** what a backup is */
const WHAT = () => t('A backup saves all router settings at this moment: networks, firewall rules, DHCP, DNS and the other OPNsense settings. Restoring brings all of them back. The emergency stop and paused networks are not changed by a restore.');

async function createBackup(left) {
    const input = h('input', { type: 'text', id: 'cw-backup-note', class: 'cw-confirm-input', maxlength: '200',
        placeholder: t('for example: before the holidays') });
    const body = h('div', null,
        h('p', null, WHAT()),
        h('p', { class: 'cw-muted' }, t('A manual backup is kept until you delete it (%s more possible).', left)),
        // label above a full-width field
        h('label', { class: 'cw-confirm-label', for: 'cw-backup-note' }, t('Note (optional)')), input);
    if (await confirmDialog(t('Create a backup now?'), body, t('Create backup'))) {
        const r = await api('snapshots/create', { note: input.value.trim() });
        flash(r.status === 'ok' ? 'success' : 'error', r.status === 'ok' ? t('Backup created.') : (r.message || t('No backup could be made.')));
        await refresh();
    }
}

async function remove(b) {
    if (await confirmDialog(t('Delete this backup?'), h('p', null, `${formatTime(b.time)} · ${b.title}`), t('Delete'), 'danger')) {
        const r = await api(`snapshots/delete/${encodeURIComponent(b.id)}`, {});
        flash(r.status === 'ok' ? 'success' : 'error', r.status === 'ok' ? t('Backup deleted.') : t('The backup could not be deleted.'));
        await refresh();
    }
}

function backupRow(b) {
    return h('li', { 'data-backup': b.id },
        h('div', { class: 'cw-backup-text' },
            h('span', { class: 'cw-backup-time' }, formatTime(b.time)),
            h('span', { class: 'cw-backup-title' }, b.title),
            // automatic is the normal case; only the others get a badge
            b.kind !== 'auto' ? h('span', null, badge(KIND[b.kind]?.() || b.kind, b.kind === 'manual' ? 'blue' : 'grey')) : null),
        h('div', { class: 'cw-backup-actions' },
            b.status === 'open' ? null : button(t('Restore'), { onclick: () => restore(b) }),
            b.kind === 'manual' ? button(t('Delete'), { kind: 'danger', onclick: () => remove(b) }) : null));
}

export async function render(el) {
    el.replaceChildren(loading());
    const data = await api('snapshots/list');
    if (data.status !== 'ok') {
        el.replaceChildren(notice('error', data.message || t('Backups could not be loaded.')));
        return;
    }
    // (rows are drawn below, newest 10 first)
    const rows = data.snapshots;
    const SHOW = 10;
    const listEl = h('ul', { class: 'cw-backup-list' });
    const more = h('div');
    const drawList = (all) => {
        listEl.replaceChildren(...(all ? rows : rows.slice(0, SHOW)).map(backupRow));
        more.replaceChildren(...(!all && rows.length > SHOW
            ? [button(t('Show older backups (%s)', rows.length - SHOW), { onclick: () => drawList(true) })] : []));
    };
    const used = rows.reduce((sum, b) => sum + b.size, 0);
    const last = data.last;
    drawList(false);
    el.replaceChildren(
        pageHeader(t('Backups'), `${t('CalmWall makes a backup before every change of your networks and settings. Restore one to go back to that moment.')} ${WHAT()}`,
            button(t('Create backup'), { kind: 'primary', disabled: data.manual_left <= 0, onclick: () => createBackup(data.manual_left) })),
        card({ class: 'cw-form-section cw-last-change' },
            h('h2', null, t('Last change')),
            last
                ? h('div', { class: 'cw-last-change-row' },
                    h('div', null, h('strong', null, last.summary), h('div', { class: 'cw-muted cw-small' }, formatTime(last.time),
                        last.failed ? ` · ${t('was not fully applied')}` : '')),
                    button(t('Undo last change'), { onclick: () => undoLastChange() }))
                : h('p', { class: 'cw-muted' }, t('No changes yet.'))),
        card({ class: 'cw-form-section' },
            h('h2', null, t('All backups')),
            rows.length ? listEl : h('p', { class: 'cw-muted' }, t('No backups yet. The first one is made with your next change.')),
            more,
            h('p', { class: 'cw-muted cw-small' },
                // the same size format as the other screens
                t('Backups use %s. Free space: %s. The newest 30 automatic backups and the newest 5 from updates are kept, counted apart; fewer automatic ones when all would use more than 100 MB; manual ones until you delete them.',
                    formatBytes(used), formatBytes(data.free)))));
}
