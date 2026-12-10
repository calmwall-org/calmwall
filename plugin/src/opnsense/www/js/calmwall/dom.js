/*
 * Tiny DOM helper. Text is always inserted as text nodes (no HTML from data).
 */

// The native replaceChildren() prints null/undefined as text ("null" under the Overview header). Every screen passes optional parts as null, as it does to h(): skip them the same way.
const nativeReplace = Element.prototype.replaceChildren;
Element.prototype.replaceChildren = function replaceChildren(...children) {
    return nativeReplace.apply(this, children.flat(Infinity).filter((c) => c !== null && c !== undefined && c !== false));
};

import { safeUrl } from 'cw/url.js';

const URL_ATTRS = new Set(['href', 'src', 'action', 'formaction', 'xlink:href']);

export function h(tag, attrs, ...children) {
    const el = document.createElement(tag);
    for (const [key, value] of Object.entries(attrs || {})) {
        if (value === null || value === undefined || value === false) {
            continue;
        }
        if (key === 'class') {
            el.className = value;
        } else if (key === 'style') {
            el.style.cssText = String(value); // through CSSOM: allowed by the page's style-src 'self'
        } else if (key.startsWith('on')) {
            if (typeof value === 'function') {
                el.addEventListener(key.slice(2), value);
            } // a handler given as text would run as code: never
        } else if (URL_ATTRS.has(key.toLowerCase())) {
            const url = safeUrl(value);
            if (url !== null) {
                el.setAttribute(key, url);
            }
        } else if (key === 'value') {
            el.value = value;
        } else if (key === 'checked') {
            el.checked = Boolean(value);
        } else if (value === true) {
            el.setAttribute(key, '');
        } else {
            el.setAttribute(key, String(value));
        }
    }
    append(el, children);
    return el;
}

/* a class name part from an API value: one plain word, never a second class such as a "good" look */
export function word(value) {
    const v = String(value ?? '');
    return /^[a-z][a-z0-9_-]*$/.test(v) ? v : 'unknown';
}

export function append(el, children) {
    for (const child of children.flat(Infinity)) {
        if (child === null || child === undefined || child === false) {
            continue;
        }
        el.append(child instanceof Node ? child : document.createTextNode(String(child)));
    }
    return el;
}

/** parse a constant SVG string (icons.js only, never data) */
export function svg(markup) {
    const tpl = document.createElement('template');
    tpl.innerHTML = markup.trim();
    return tpl.content.firstChild;
}

export function debounce(fn, ms) {
    let timer = null;
    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), ms);
    };
}
