/*
 * times in the router's texts: U+E000 time:<epoch seconds> U+E001 (date: for a day), written in this
 * browser's language and time zone; private-use characters, so typed text is never taken for a time
 */
const MARK = /\uE000(time|date):(\d{1,12})\uE001/g;

/** every string in an answer of the router, with its time marks written out */
export function localTimes(value, format) {
    if (typeof value === 'string') {
        return value.includes('\uE000') ? value.replace(MARK, (m, kind, n) => (kind === 'date'
            ? new Date(Number(n) * 1000).toLocaleDateString() : format(Number(n)))) : value;
    }
    if (Array.isArray(value)) {
        return value.map((v) => localTimes(v, format));
    }
    if (value && typeof value === 'object') {
        return Object.fromEntries(Object.entries(value).map(([k, v]) => [k, localTimes(v, format)]));
    }
    return value;
}
