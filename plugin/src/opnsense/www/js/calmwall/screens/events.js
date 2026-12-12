/*
 * Events. Filled by the engine.
 */
import { h, word } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { card, formatTime, loading, pageHeader } from 'cw/ui.js';

export async function render(el) {
    el.replaceChildren(loading());
    const { events } = await api('events/search?limit=200');
    const rows = events.map((e) => h('li', { class: `cw-event cw-event-${word(e.severity)}` },
        h('span', { class: 'cw-event-message' }, e.message,
            e.details ? h('details', { class: 'cw-event-details' }, h('summary', null, t('Technical details')),
                h('code', null, e.details)) : null),
        h('span', { class: 'cw-event-time' }, formatTime(e.time))));
    el.replaceChildren(
        pageHeader(t('Events'), t('What happened on your router, newest first.')),
        card(null, rows.length ? h('ul', { class: 'cw-event-list' }, rows)
            : h('p', { class: 'cw-muted' }, t('No events yet. Changes, protection and update events will show up here.'))));
}
