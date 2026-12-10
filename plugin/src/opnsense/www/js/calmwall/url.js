/*
 * Links built from data (list pages, Health actions, the router address) may only go to the app
 * itself, the router, or a web page: never a script URL. Browsers skip leading spaces and control
 * characters, so the check is on the very first characters.
 */
export function safeUrl(value) {
    const url = String(value);
    return /^(#|\/(?![/\\])|https?:\/\/)/i.test(url) && !BLANKS.test(url) ? url : null;
}

// browsers drop tabs and newlines anywhere in a URL: "/\t/evil.example" is "//evil.example"
const BLANKS = /[\s\x00-\x1f\x7f]/;

/*
 * A CalmWall API path ("networks/info/<id>?x=1"): words and ids only, never a dot segment. The
 * URL parser resolves "../" and "%2e%2e/" and the request would keep the CSRF token.
 */
export function safeApiPath(value) {
    const path = String(value);
    const route = path.split('?')[0];
    return /^[a-z_]+(\/[A-Za-z0-9_.%:-]+)*$/.test(route)
        && !route.split('/').some((s) => /^(\.|%2e)+$/i.test(s) || /\.\.|%2e%2e|%2e\.|\.%2e/i.test(s))
        && !/%(2f|5c)/i.test(route) && !/[#\\]/.test(path) && !BLANKS.test(path) ? path : null;
}

/* a page of the router itself: one leading "/", never another host */
export function routerPath(value) {
    const url = String(value);
    return /^\/(?![/\\])/.test(url) && !BLANKS.test(url) ? url : null;
}
