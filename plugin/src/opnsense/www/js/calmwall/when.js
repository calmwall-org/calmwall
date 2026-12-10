/*
 * Times inside the router's texts: U+E000 time:<epoch seconds> U+E001, or date: for a day. The page
 * writes them out in this browser's language and time zone (format: i18n formatTime). The frame is
 * private-use characters, so a name or note a person typed is never taken for a time. No imports.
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
