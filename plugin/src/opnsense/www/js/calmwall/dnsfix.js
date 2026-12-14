/*
 * "Find a DNS that works" and "Try encrypted again": the router tests each choice with a real lookup,
 * saves the first that works (backup first) and applies it like any change; none works, nothing changes
 */
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { flash, refresh } from 'cw/flash.js';
import { flashApplied } from 'cw/ended.js';

export async function findDns(btn, only = '') {
    btn.disabled = true;
    btn.textContent = t('Testing… (up to a minute)');
    // a DNS that works is saved and applied in one request
    const r = await api('dns/find', only ? { only, apply: true } : { apply: true }, { timeout: 720000 });
    const applied = r.apply || { status: 'ok' };
    if (r.status !== 'ok') {
        flash('error', r.message || t('The test did not work.'));
    } else {
        flashApplied(applied, r.line);
    }
    await refresh();
}
