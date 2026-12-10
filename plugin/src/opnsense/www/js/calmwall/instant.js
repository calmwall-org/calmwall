/*
 * Instant apply: a change that cannot cut access to the router (a domain list entry, a threat list
 * on/off) is saved and applied in one request, without the bar and without the confirm window. A
 * toast says what happened and offers Undo. An apply that did not run takes the save back.
 */
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { toast } from 'cw/toast.js';

/**
 * Save and apply in one request. Applied: a toast with line(answer) and Undo. Ran and failed: a toast with the
 * reason, the change stays saved. Not saved, or taken back: {ok: false, message} for the caller.
 */
export async function instant(path, body, line, undo) {
    let r;
    try {
        r = await api(path, { ...body, apply: true }, { direct: true });
    } catch (e) {
        r = { status: 'failed', message: e.message };
    }
    const a = r.apply;
    if (!a || a.put_back) {
        return { ok: false, saved: false, answer: r, message: a ? (a.status_msg || a.message) : (r.message || t('Not saved.')) };
    }
    if (a.status !== 'ok') {
        toast(a.status_msg || a.message || t('The change could not be applied.'), { kind: 'error' });
        return { ok: false, saved: true, answer: r };
    }
    toast(line(r), undo ? { action: { label: t('Undo'), onclick: () => undo(r) } } : {});
    return { ok: true, saved: true, answer: r };
}

/**
 * One entry of a domain list: {list: router|lan|<uuid>, which: allow|block, op: add|remove, domain}.
 * onDone(result) gets {allow, block} after a change (also after its Undo). Resolves {ok, message}.
 */
export async function changeList(entry, onDone) {
    const res = await instant('dns/list', entry, (r) => r.line, (r) => changeList(r.undo, onDone));
    if (res.saved) {
        onDone?.(res.answer);
    }
    return { ok: res.saved, message: res.message, allow: res.answer.allow, block: res.answer.block };
}
