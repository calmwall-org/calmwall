/*
 * Address plan helpers for the network form.
 * Pure functions, no imports (unit-tested in Node).
 */

/** fields that follow the VLAN tag and the mask until the user edits them */
export const AUTO_FIELDS = ['subnet', 'gateway', 'dhcp_start', 'dhcp_end'];

export const PREFIXES = [16, 20, 22, 23, 24, 25, 26, 27, 28, 29, 30];

export function isValidBase(base) {
    const m = /^(\d{1,3})\.(\d{1,3})$/.exec(base || '');
    return m !== null && +m[1] <= 255 && +m[2] <= 255;
}

function toInt(ip) {
    const m = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/.exec(String(ip || '').trim());
    if (m === null || m.slice(1).some((x) => +x > 255)) {
        return null;
    }
    return ((+m[1] << 24) >>> 0) + (+m[2] << 16) + (+m[3] << 8) + +m[4];
}

function toIp(n) {
    return [n >>> 24, (n >>> 16) & 255, (n >>> 8) & 255, n & 255].join('.');
}

/**
 * Network, gateway (first usable) and DHCP range: from /26 up network+15 ... broadcast-10
 * (.15-.245 for a /24), smaller subnets gateway+1 ... broadcast-1; null when invalid.
 */
export function rangeFor(address, prefix) {
    const ip = toInt(address);
    const p = Number(prefix);
    if (ip === null || !Number.isInteger(p) || p < 8 || p > 30) {
        return null;
    }
    const size = 2 ** (32 - p);
    const network = Math.floor(ip / size) * size;
    const broadcast = network + size - 1;
    const [start, end] = size >= 64 ? [network + 15, broadcast - 10] : [network + 2, broadcast - 1];
    return {
        subnet: toIp(network), prefix: String(p), gateway: toIp(network + 1),
        dhcp_start: toIp(start), dhcp_end: toIp(end),
    };
}

/** suggested addresses for a tag: <base>.<tag>.0 with the given mask; null for tags above 255 */
export function derive(base, tag, prefix = '24') {
    const n = Number(tag);
    if (!isValidBase(base) || !Number.isInteger(n) || n < 1 || n > 255 || String(tag).trim() === '') {
        return null;
    }
    return rangeFor(`${base}.${n}.0`, prefix);
}

function follow(form, before, after) {
    const out = { ...form };
    if (after === null) {
        return out;
    }
    for (const field of AUTO_FIELDS) {
        const value = out[field];
        if (value === '' || value === undefined || value === null || (before !== null && value === before[field])) {
            out[field] = after[field];
        }
    }
    return out;
}

/**
 * New form state after the tag changed: a field follows the tag when it is empty or still
 * equal to what the old tag suggested (the user did not edit it).
 */
export function autofill(form, base, oldTag, newTag) {
    const prefix = form.prefix || '24';
    return { ...follow(form, derive(base, oldTag, prefix), derive(base, newTag, prefix)), tag: newTag };
}

/**
 * New form state after the mask changed: network address, gateway and DHCP range are derived
 * from the real subnet again, unless the user edited them.
 */
export function changePrefix(form, newPrefix) {
    const before = rangeFor(form.subnet, form.prefix || '24');
    const after = rangeFor(form.subnet, newPrefix);
    return { ...follow(form, before, after), prefix: String(newPrefix) };
}

export function splitCidr(cidr) {
    const [subnet, prefix] = String(cidr || '').split('/');
    return { subnet: subnet || '', prefix: prefix || '24' };
}

/** usable host addresses of a prefix, e.g. 24 -> 254 */
export function hostCount(prefix) {
    const p = Number(prefix);
    return p >= 31 ? 0 : 2 ** (32 - p) - 2;
}
