/*
 * CalmWall UI strings. English source strings; translations come from the server
 * (OPNsense gettext, see library/OPNsense/CalmWall/Ui/UiStrings.php). No imports (unit-tested in Node).
 */
let dict = {};

export function setStrings(strings) {
    dict = strings || {};
}

/** t('Network "%s" was created', name): translated, with %s / %d filled in order */
export function t(source, ...args) {
    const text = Object.prototype.hasOwnProperty.call(dict, source) ? dict[source] : source;
    let i = 0;
    return text.replace(/%[sd]/g, () => String(args[i++] ?? ''));
}

/** tn('%s device online', '%s devices online', count): the form for the count; args default to the count */
export function tn(singular, plural, count, ...args) {
    return t(Number(count) === 1 ? singular : plural, ...(args.length ? args : [count]));
}

/** epoch seconds in this browser's language and time zone: "Today, 09:30" or the date and time */
export function formatTime(seconds) {
    if (!seconds) {
        return '';
    }
    const date = new Date(seconds * 1000);
    const now = new Date();
    const sameDay = date.toDateString() === now.toDateString();
    const time = date.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
    return sameDay ? t('Today, %s', time) : `${date.toLocaleDateString()} ${time}`;
}
