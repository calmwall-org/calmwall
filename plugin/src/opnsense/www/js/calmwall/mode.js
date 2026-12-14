/*
 * Simple and Advanced are one UI: a body class hides the advancedOnly parts; also the start state:
 * a new install, and View only (a router set up by hand, which CalmWall only looks at)
 */
import { api } from 'cw/api.js';
import { t } from 'cw/i18n.js';

// until the router says "managed" (or when it says something unknown) nothing offers a change
const state = { setup_state: 'done', ui_mode: 'advanced', simple_offer: 'none', read_only: false, mode: 'unknown', power: false };

function paint() {
    // View only shows every part (nothing in it changes the router)
    const simple = state.ui_mode === 'simple' && !isViewOnly();
    document.body.classList.toggle('is-simple', simple);
    document.body.classList.toggle('is-advanced', !simple);
    document.body.classList.toggle('is-view-only', isViewOnly());
}

// no answer is not a fact: the page says so with Retry instead of claiming "View only"
let answered = false;

/** read at the start (status API), and again by Retry */
export async function loadMode() {
    try {
        const s = await api('status');
        if (s && typeof s.mode === 'string' && typeof s.setup_state === 'string') {
            for (const k of Object.keys(state)) {
                if (s[k] !== undefined) {
                    state[k] = s[k];
                }
            }
            answered = true;
        }
    } catch (e) {
        // stays unanswered: nothing offers a change, and nothing says what the router is
    }
    paint();
    return state;
}

export const noAnswer = () => !answered;
export const noAnswerLine = () => t('The router did not answer, so CalmWall cannot show what it has. Nothing was changed.');

export const mode = () => state;
export const isViewOnly = () => state.mode !== 'managed';
export const isSimple = () => state.ui_mode === 'simple' && !isViewOnly();
export const isNewInstall = () => state.setup_state !== 'done' && !isViewOnly();
/** the router would let this caller restart it (an admin, no Strict security, no newer settings) */
export const mayPower = () => state.power === true;

/** the line on every page, in the wizard choice and on About while CalmWall only looks */
export const viewOnlyLine = () => t('View only: CalmWall only shows what this router has. It changes nothing.');

/** after "Just look" in the wizard: it is never switched back */
export function lookOnly() {
    state.mode = 'view';
    paint();
}

/** switch the mode (any time), resolves true when the router saved it */
export async function setMode(uiMode) {
    const r = await api('setup/mode', { ui_mode: uiMode });
    if (r.status === 'ok') {
        state.ui_mode = r.ui_mode;
        state.simple_offer = state.simple_offer === 'show' ? 'dismissed' : state.simple_offer;
        paint();
        return true;
    }
    return false;
}

export async function dismissOffer() {
    state.simple_offer = 'dismissed';
    await api('setup/offer', { answer: 'dismissed' }).catch(() => {});
}

/** after the setup wizard saved */
export function setupDone(uiMode) {
    state.setup_state = 'done';
    state.ui_mode = uiMode;
    paint();
}

/** a part of a page that only Advanced shows */
export function advancedOnly(el) {
    el?.classList?.add('cw-advanced-only');
    return el;
}

/** a part of a page that only Simple shows */
export function simpleOnly(el) {
    el?.classList?.add('cw-simple-only');
    return el;
}
