/*
 * small inline SVG charts for the Overview and the Protection page, without a chart library; the SVG
 * is built with createElementNS, never from markup, so no data ever becomes HTML
 */

const NS = 'http://www.w3.org/2000/svg';

function el(tag, attrs, ...children) {
    const node = document.createElementNS(NS, tag);
    for (const [k, v] of Object.entries(attrs || {})) {
        if (v !== null && v !== undefined) {
            node.setAttribute(k, String(v));
        }
    }
    for (const c of children.flat()) {
        if (c) {
            node.append(c instanceof Node ? c : document.createTextNode(String(c)));
        }
    }
    return node;
}

/**
 * [[time, value|null], ...] -> polyline segments in a width x height box (y grows down);
 * unknown values break the line; max is the top of the box (at least 1)
 */
export function linePoints(points, width, height, max, t0, t1) {
    const span = Math.max(1, t1 - t0);
    const top = Math.max(1e-9, max);
    const segs = [];
    let cur = [];
    for (const [t, v] of points) {
        if (v === null || v === undefined || t < t0) {
            if (cur.length) {
                segs.push(cur);
            }
            cur = [];
            continue;
        }
        const x = Math.round(((t - t0) / span) * width * 10) / 10;
        const y = Math.round((height - (Math.min(v, top) / top) * height) * 10) / 10;
        cur.push([x, y]);
    }
    if (cur.length) {
        segs.push(cur);
    }
    return segs;
}

/** a "nice" top for an axis: 1, 2 or 5 times a power of ten, at least the largest value */
export function niceMax(values) {
    const m = Math.max(0, ...values.filter((v) => typeof v === 'number'));
    if (m <= 0) {
        return 1;
    }
    const p = 10 ** Math.floor(Math.log10(m));
    for (const f of [1, 2, 5, 10]) {
        if (m <= f * p) {
            return f * p;
        }
    }
    return 10 * p;
}

/** 41300000000 -> "41.3 GB" (decimal units, like internet providers count) */
export function formatBytes(n) {
    if (n === null || n === undefined) {
        return '—';
    }
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let i = 0;
    let v = n;
    while (v >= 1000 && i < units.length - 1) {
        v /= 1000;
        i++;
    }
    return `${i === 0 ? Math.round(v) : v.toFixed(v >= 100 ? 0 : 1)} ${units[i]}`;
}

/** bytes per second -> "12.4 Mbit/s" */
export function formatRate(bps) {
    if (bps === null || bps === undefined) {
        return '—';
    }
    const bits = bps * 8;
    const units = ['bit/s', 'kbit/s', 'Mbit/s', 'Gbit/s'];
    let i = 0;
    let v = bits;
    while (v >= 1000 && i < units.length - 1) {
        v /= 1000;
        i++;
    }
    return `${v.toFixed(v >= 100 || i === 0 ? 0 : 1)} ${units[i]}`;
}

function pathOf(seg) {
    return seg.map(([x, y], i) => `${i ? 'L' : 'M'}${x},${y}`).join(' ');
}

const r1 = (v) => Math.round(v * 10) / 10;

/**
 * monotone cubic (Fritsch–Carlson) through every point: smooth, yet never above or below its two
 * neighbours, so each peak is a real reading; returns [[x, y] start, [c1, c2, end] per piece]
 */
export function smoothPieces(seg) {
    const n = seg.length;
    if (n < 3) {
        return [seg[0], ...seg.slice(1).map((p) => [p, p, p])];
    }
    const h = [];
    const d = [];
    for (let i = 0; i < n - 1; i++) {
        h.push(seg[i + 1][0] - seg[i][0]);
        d.push(h[i] > 0 ? (seg[i + 1][1] - seg[i][1]) / h[i] : 0);
    }
    const m = [d[0]];
    for (let i = 1; i < n - 1; i++) {
        m.push(d[i - 1] * d[i] <= 0 ? 0 : (d[i - 1] + d[i]) / 2);
    }
    m.push(d[n - 2]);
    for (let i = 0; i < n - 1; i++) {
        if (d[i] === 0) {
            m[i] = 0;
            m[i + 1] = 0;
            continue;
        }
        const a = m[i] / d[i];
        const b = m[i + 1] / d[i];
        const s = a * a + b * b;
        if (s > 9) {
            const t = 3 / Math.sqrt(s);
            m[i] = t * a * d[i];
            m[i + 1] = t * b * d[i];
        }
    }
    const pieces = [seg[0]];
    for (let i = 0; i < n - 1; i++) {
        const [x0, y0] = seg[i];
        const [x1, y1] = seg[i + 1];
        pieces.push([[r1(x0 + h[i] / 3), r1(y0 + (m[i] * h[i]) / 3)], [r1(x1 - h[i] / 3), r1(y1 - (m[i + 1] * h[i]) / 3)], [x1, y1]]);
    }
    return pieces;
}

function smoothPathOf(seg) {
    const [start, ...rest] = smoothPieces(seg);
    return `M${start[0]},${start[1]} ` + rest.map(([c1, c2, p]) => `C${c1[0]},${c1[1]} ${c2[0]},${c2[1]} ${p[0]},${p[1]}`).join(' ');
}

/**
 * series: [{points: [[t, v]], kind: 'down'|'up'|'cpu'|'mem'|'latency', fill}]
 * opts: {t0, t1, height, width, label, axis: [[t, text]], max, unit(v), smooth}
 */
export function lineChart(series, opts) {
    const W = opts.width || 600;
    const H = opts.height || 180;
    const max = opts.max || niceMax(series.flatMap((s) => s.points.map((p) => p[1])));
    const svg = el('svg', { viewBox: `0 0 ${W} ${H + 18}`, class: `cw-chart ${opts.class || ''}`, role: 'img', 'aria-label': opts.label });
    for (const f of [0, 0.5, 1]) {
        svg.append(el('line', { x1: 0, x2: W, y1: H * f, y2: H * f, class: f === 1 ? 'cw-chart-base' : 'cw-chart-grid' }));
    }
    if (opts.unit) {
        svg.append(el('text', { x: 2, y: 11, class: 'cw-chart-axis' }, opts.unit(max)));
    }
    for (const s of series) {
        for (const seg of linePoints(s.points, W, H, max, opts.t0, opts.t1)) {
            const d = opts.smooth && seg.length > 1 ? smoothPathOf(seg) : pathOf(seg);
            if (s.fill && seg.length > 1) {
                svg.append(el('path', { d: `${d} L${seg[seg.length - 1][0]},${H} L${seg[0][0]},${H} Z`, class: `cw-chart-area is-${s.kind}` }));
            }
            svg.append(el('path', { d, class: `cw-chart-line is-${s.kind}` }));
        }
    }
    for (const [tt, text] of opts.axis || []) {
        const x = ((tt - opts.t0) / Math.max(1, opts.t1 - opts.t0)) * W;
        svg.append(el('text', { x: Math.min(W - 30, Math.max(0, x)), y: H + 15, class: 'cw-chart-axis' }, text));
    }
    return svg;
}

/** small line without axes (latency on the Internet card) */
export function sparkline(points, label, kind = 'good') {
    const known = points.filter((p) => p[1] !== null);
    if (known.length < 2) {
        return null;
    }
    const t0 = points[0][0];
    const t1 = points[points.length - 1][0];
    const max = niceMax(known.map((p) => p[1]));
    const svg = el('svg', { viewBox: '0 0 200 40', class: 'cw-spark', role: 'img', 'aria-label': label, preserveAspectRatio: 'none' });
    for (const seg of linePoints(points, 200, 36, max, t0, t1)) {
        svg.append(el('path', { d: pathOf(seg.map(([x, y]) => [x, y + 2])), class: `cw-chart-line is-${kind}` }));
    }
    return svg;
}

/**
 * tiny bars, one per day (the Protection card's threats blocked per day);
 * values: [[time, number | null], ...]; null = not known (drawn as an empty slot)
 */
export function miniBars(values, label) {
    if (!values.length) {
        return null;
    }
    const max = Math.max(1, ...values.map((v) => v[1] || 0));
    const w = 200 / values.length;
    const svg = el('svg', { viewBox: '0 0 200 40', class: 'cw-minibars', role: 'img', 'aria-label': label, preserveAspectRatio: 'none' });
    values.forEach(([, v], i) => {
        const hgt = v ? Math.max(2, (36 * v) / max) : 1;
        svg.append(el('rect', { x: (i * w + w * 0.15).toFixed(1), y: (40 - hgt).toFixed(1), width: (w * 0.7).toFixed(1), height: hgt.toFixed(1),
            class: v === null ? 'cw-mbar is-unknown' : 'cw-mbar' }));
    });
    return svg;
}

/** hour axis labels for a 24 h chart: 00:00 / 06:00 / 12:00 / 18:00 inside [t0, t1] */
export function hourAxis(t0, t1) {
    const out = [];
    const d = new Date(t0 * 1000);
    d.setMinutes(0, 0, 0);
    for (let x = d.getTime() / 1000; x <= t1; x += 3600) {
        const h = new Date(x * 1000).getHours();
        if (x >= t0 && h % 6 === 0) {
            out.push([x, `${String(h).padStart(2, '0')}:00`]);
        }
    }
    return out;
}

/** day axis labels for the month chart: the start day and every 7th day after it */
export function dayAxis(t0, t1) {
    const out = [];
    // calendar days, not 86400 s steps: a day with a clock change is 23 or 25 hours long
    const d = new Date(t0 * 1000);
    for (let i = 0; d.getTime() / 1000 <= t1; i++, d.setDate(d.getDate() + 1)) {
        if (i % 7 === 0) {
            out.push([Math.floor(d.getTime() / 1000), `${d.getDate()}.${d.getMonth() + 1}.`]);
        }
    }
    return out;
}
