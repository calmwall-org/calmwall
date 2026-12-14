/*
 * OPNsense update steps read from markers in its firmware log; the bar never goes back and
 * reaches 100 % only after Check; no imports (unit-tested in Node)
 */
export const STEPS = ['download', 'install', 'restart', 'check'];

const RANGE = { download: [0, 30], install: [30, 80], restart: [80, 95], check: [95, 100] };
// seconds until a step's bar is about two thirds of the way to its cap
const PACE = { download: 120, install: 300, restart: 120, check: 30 };

/** the step a firmware log shows (lines in order) */
export function stepOf(lines, reboot) {
    const text = lines.join('\n');
    if (reboot || /Please reboot|rebooting/i.test(text)) {
        return 'restart';
    }
    if (/^\s*(\[\d+\/\d+\]\s*)?(Installing|Upgrading|Reinstalling|Extracting)\b/im.test(text)) {
        return 'install';
    }
    return 'download';
}

/** the bar in percent: creeps towards the step's cap, never below `before` */
export function percent(step, secondsInStep, before = 0) {
    const [from, cap] = RANGE[step];
    const p = from + (cap - from) * (1 - Math.exp(-Math.max(0, secondsInStep) / PACE[step]));
    return Math.max(before, Math.min(cap, Math.floor(p)));
}

/** a later step never gives way to an earlier one (a log that is cut or starts again) */
export function later(a, b) {
    return STEPS.indexOf(b) > STEPS.indexOf(a) ? b : a;
}

/** the Check step after the restart, by the router's uptime: services come up, then the boot finishes the job */
export function checkLine(settling) {
    if (!settling) {
        return 'finishing';
    }
    return settling.uptime >= 600 ? 'long' : settling.uptime >= settling.until - settling.since ? 'almost' : 'finishing';
}

/** "4:05" / "1:02:10" */
export function elapsed(seconds) {
    const s = Math.max(0, Math.floor(seconds));
    const two = (n) => String(n).padStart(2, '0');
    return s >= 3600 ? `${Math.floor(s / 3600)}:${two(Math.floor(s / 60) % 60)}:${two(s % 60)}` : `${Math.floor(s / 60)}:${two(s % 60)}`;
}
