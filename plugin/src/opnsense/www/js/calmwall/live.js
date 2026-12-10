/*
 * Live internet traffic on the Overview: readings of the router's byte counters (overview/live)
 * become rates. Pure functions, no imports (unit-tested in Node).
 */

/** one reading every 2 seconds, 31 points: the last minute */
export const EVERY = 2000;
export const POINTS = 31;
/** a longer pause between two readings (hidden tab, busy router) is a gap, not an average */
export const MAX_GAP = 10000;
/** above 100 Gbit/s the counters were reset or replaced, not measured */
const LIMIT = 12.5e9;
const BACKOFF_MAX = 30000;

/**
 * Bytes per second between two readings {time (ms), rx, tx}: [received, sent], or null when there
 * is no honest number (first reading, a gap, a counter that went back or jumped).
 */
export function rate(prev, cur) {
    if (!prev || !cur) {
        return null;
    }
    const dt = cur.time - prev.time;
    if (!(dt > 0) || dt > MAX_GAP) {
        return null;
    }
    const v = [cur.rx - prev.rx, cur.tx - prev.tx].map((d) => (d * 1000) / dt);
    return v.every((x) => Number.isFinite(x) && x >= 0 && x <= LIMIT) ? v : null;
}

export function start() {
    return { last: null, points: [], now: null, networks: {} };
}

/**
 * The next state after one overview/live answer. points: [time (s), download, upload], null for a
 * gap; networks: uuid or "lan" -> bytes per second in both directions.
 */
export function step(state, r) {
    const at = (time, c) => (Array.isArray(c) ? { time, rx: c[0], tx: c[1] } : null);
    const before = (c) => (state.last ? at(state.last.time, c) : null);
    const wan = rate(before(state.last?.wan), at(r.time, r.wan));
    const networks = {};
    for (const [key, c] of Object.entries(r.networks || {})) {
        const v = rate(before(state.last?.networks?.[key]), at(r.time, c));
        if (v) {
            networks[key] = v[0] + v[1];
        }
    }
    return {
        last: r,
        points: [...state.points, [r.time / 1000, wan ? wan[0] : null, wan ? wan[1] : null]].slice(-POINTS),
        now: wan,
        networks,
    };
}

/** the wait before the next reading after a failed one: doubles, at most 30 seconds */
export function backoff(delay) {
    return Math.min(BACKOFF_MAX, Math.max(EVERY, delay) * 2);
}
