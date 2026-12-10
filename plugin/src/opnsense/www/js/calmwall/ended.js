/*
 * An apply or stop whose rules are in place but whose open connections did not all end answers
 * "partial": it was applied, and a warning says what is left, with "End open connections again".
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { button, notice } from 'cw/ui.js';
import { flash } from 'cw/flash.js';

export function notEndedNotice(text) {
    const again = button(t('End open connections again'));
    const el = notice('warn', h('span', null, text), ' ', again);
    el.classList.add('cw-not-ended');
    again.addEventListener('click', async () => {
        again.disabled = true;
        let r;
        try {
            r = await api('networks/end_again', {});
        } catch (e) {
            r = { status: 'error', message: e.message };
        }
        el.replaceWith(r.status === 'ok' ? notice('success', r.message)
            : r.status === 'partial' ? notEndedNotice(r.message)
                : notice('error', r.message || t('The open connections could not be ended.')));
    });
    return el;
}

/** the answer of an apply or stop as the next screen's message; okText null: nothing on success */
export function flashApplied(r, okText) {
    if (r.status === 'ok') {
        if (okText) {
            flash('success', okText);
        }
    } else if (r.status === 'partial') {
        flash('not_ended', r.message);
    } else if (r.status === 'busy') {
        flash('error', r.message || t('Another change is being applied right now. Try again in a moment.'));
    } else {
        flash('error', r.status_msg || r.message || t('The change could not be applied.'));
    }
}
