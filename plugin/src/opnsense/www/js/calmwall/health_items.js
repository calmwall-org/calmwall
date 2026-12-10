/*
 * The names a Health line lists (rules, objects), for any colour. Pure: tested in Node.
 */

/** the line's items exactly as the router stores them, or null when it has none */
export function healthItems(check) {
    const items = check?.items;
    return Array.isArray(items) && items.length && items.every((x) => typeof x === 'string') ? items : null;
}
