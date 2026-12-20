/*
 * setup wizard; the answers stay in this browser until Apply; then the usual engine runs:
 * pre-flight, the progress window and the 2-minute confirm
 */
import { h } from 'cw/dom.js';
import { t } from 'cw/i18n.js';
import { api } from 'cw/api.js';
import { button, icon, idsChoices, justMovedNotice, loading, notice } from 'cw/ui.js';
import { notEndedNotice } from 'cw/ended.js';
import { closeApplying, openApplying } from 'cw/applying.js';
import { lookOnly, setupDone, viewOnlyLine } from 'cw/mode.js';
import { attribution } from 'cw/screens/about.js';
import { currentPassword, passwordFields, twoStepSetup } from 'cw/login.js';
import { isSignedOut } from 'cw/signedout.js';
import { follow, osUpdateResult, runCheck, updateThroughCalmWall } from 'cw/screens/updates.js';

/** the router page is always HTTPS (OPNsense's web GUI), also when this page is a test mock */
const ROUTER_SCHEME = 'https:';

const KEY = 'calmwall.setup';
const STEPS = ['welcome', 'login', 'ports', 'vlans', 'networks', 'protection', 'ready', 'done'];
const tech = (text) => h('span', { class: 'cw-tech' }, ` (${text})`);

function load() {
    try {
        return JSON.parse(sessionStorage.getItem(KEY) || 'null');
    } catch (e) {
        return null;
    }
}
function store(s) {
    try {
        sessionStorage.setItem(KEY, JSON.stringify(s));
    } catch (e) {
        // private mode: the answers live only in this page
    }
}

/**
 * the next step from a step and the answers. "I know networking" skips the VLAN explanation; the
 * the no-VLAN path still sees screen 4 with Home and the address plan only
 */
export function nextStep(step, a) {
    const i = STEPS.indexOf(step);
    const next = STEPS[Math.min(i + 1, STEPS.length - 1)];
    return next === 'vlans' && a.advanced ? 'networks' : next;
}

export function prevStep(step, a) {
    const i = STEPS.indexOf(step);
    const prev = STEPS[Math.max(i - 1, 0)];
    return prev === 'vlans' && a.advanced ? 'ports' : prev;
}

/** the only choice on a router set up before CalmWall came */
function justLook(found) {
    const said = h('div', { 'aria-live': 'polite' });
    const look = button(t('Just look'), { kind: 'primary', onclick: async () => {
        look.disabled = true;
        const r = await api('setup/look', {}).catch((e) => ({ message: e.message }));
        if (r.status === 'ok') {
            lookOnly();
            window.location.hash = '#/overview';
            return;
        }
        look.disabled = false;
        said.replaceChildren(notice('error', r.message || t('This did not work. Try again.')));
    } });
    return h('div', { class: 'cw-setup', 'data-step': 'look' },
        h('header', { class: 'cw-setup-head' },
            h('div', { class: 'cw-setup-brand' }, icon('logo'), h('strong', null, 'CalmWall'), h('span', { class: 'cw-muted' }, t('Setup')))),
        h('div', { class: 'cw-setup-body' },
            h('h1', null, t('This router is already set up')),
            h('p', { class: 'cw-setup-lead' }, t('CalmWall found what you set up before:')),
            h('ul', { class: 'cw-setup-found' }, found.map((line) => h('li', null, line))),
            h('p', null, t('CalmWall can manage a router it set up itself. For this one it shows what you have.')),
            h('section', { class: 'cw-setup-note' }, h('h2', null, t('Just look')),
                h('p', null, viewOnlyLine()),
                h('p', { class: 'cw-muted' }, t('You see your networks, firewall rules, traffic, Health and events. Nothing in your router is changed or switched on or off.'))),
            said, attribution()),
        h('footer', { class: 'cw-setup-foot' }, h('span'), look));
}

/** OPNsense running from the install stick: nothing set up here survives a restart */
function installFirst() {
    return h('div', { class: 'cw-setup', 'data-step': 'install-first' },
        h('header', { class: 'cw-setup-head' },
            h('div', { class: 'cw-setup-brand' }, icon('logo'), h('strong', null, 'CalmWall'), h('span', { class: 'cw-muted' }, t('Setup')))),
        h('div', { class: 'cw-setup-body' },
            h('h1', null, t('Install first')),
            h('p', { class: 'cw-setup-lead' }, t('OPNsense is running from the install stick. Install it first, then set up CalmWall.')),
            h('ol', null,
                h('li', null, t("At the router's screen, log in as 'installer'.")),
                h('li', null, t('Follow the installer and choose a new root password.')),
                h('li', null, t('Remove the stick when the router restarts, then open this page again.'))),
            h('p', { class: 'cw-muted' }, t('Nothing you set up now would be kept: the stick is read-only.'))));
}

// the last page names what was switched on, never "protected" for a choice that turned it all off
// what is on now: the apply is done; Active Protection starts only after its confirmation
function protectedLine(a) {
    const ads = a.ads !== 'off';
    const ids = a.ids !== 'off';
    return ads && ids ? t('Ad blocking is on now; Active Protection is starting.')
        : ads ? t('Ad blocking is on now; Active Protection is off.')
            : ids ? t('Ad blocking is off; Active Protection is starting.')
                : t('Ad blocking and Active Protection are off. You can turn them on any time on the Protection page.');
}

/**
 * the LAN moves to its new address: what to do now, in large plain words; the new address is
 * named only once the move happened: the old one stops answering, or the router says it moved
 */
const MOVE_WAIT = 5 * 60 * 1000;

export function moving(move) {
    const address = `${location.protocol}//${move.gateway}`;
    const body = h('div', { class: 'cw-setup-body' }, h('h1', null, t('Your network gets its new addresses')),
        h('p', { class: 'cw-setup-lead', role: 'status' }, t('Changing the address…')));
    const moved = () => body.replaceChildren(h('h1', null, t('Your network gets its new addresses')),
        h('div', { class: 'cw-notice cw-notice-info cw-move-notice', role: 'status' },
            h('p', null, t('The address changes to %s. Unplug the cable for 20 seconds or restart the computer, then open that address.', address)),
            h('p', null, h('a', { href: `${address}/ui/calmwall#/setup/moved`, class: 'cw-btn cw-btn-primary cw-move-link' }, address))),
        h('p', { class: 'cw-muted' }, t('If that address does not open in 5 minutes, use the router\'s console or reset it.')),
        h('p', { class: 'cw-small cw-muted' }, t('The browser warns once that the new address is "not private": the router made its own certificate. Check the address, then continue.')));
    (async () => {
        // a move takes about a minute; one that never started is not waited for for ever
        const end = Date.now() + MOVE_WAIT;
        for (let silent = 0; silent < 3;) {
            if (Date.now() > end) {
                body.replaceChildren(h('h1', null, t('The address did not change')),
                    notice('warn', t('The router has not changed its address after 5 minutes. It keeps the old address and works as before.')),
                    h('p', null, t('Wait 15 minutes, then open CalmWall again and press Apply once more. Until then the router refuses other changes.')),
                    h('p', null, button(t('Open CalmWall'), { kind: 'primary', onclick: () => location.reload() })));
                return;
            }
            await new Promise((r) => setTimeout(r, 2000));
            let r;
            try {
                r = await api('setup/move', undefined, { timeout: 4000 });
            } catch (e) {
                silent++; // the old address went away
                continue;
            }
            silent = 0;
            if (r.state === 'moved') {
                break;
            }
            if (r.state === 'failed') {
                body.replaceChildren(h('h1', null, t('The address did not change')),
                    notice('error', r.message || t('The LAN address was not changed. The old address stays.')),
                    h('p', null, button(t('Open CalmWall'), { kind: 'primary', onclick: () => location.reload() })));
                return;
            }
        }
        moved();
    })();
    return h('div', { class: 'cw-setup', 'data-step': 'moving' }, body);
}

export async function render(el) {
    document.body.classList.add('is-setup');
    el.replaceChildren(loading());
    let facts = await api('setup/facts');
    // opened at the new address a moment before the router marked the setup as done
    for (let i = 0; i < 15 && location.hash === '#/setup/moved' && facts.fresh; i++) {
        await new Promise((r) => setTimeout(r, 2000));
        facts = await api('setup/facts');
    }
    if (facts.status !== 'ok') {
        el.replaceChildren(notice('error', facts.message || t('The setup could not be loaded.')));
        return;
    }
    if (facts.live) {
        el.replaceChildren(installFirst());
        return;
    }
    // opened at the new address after the LAN moved: the setup is done, its last screen follows
    const arrived = location.hash === '#/setup/moved' && !facts.fresh;
    if (!arrived && facts.existing?.found?.length) {
        // a router set up by hand: CalmWall only looks, so nothing here may touch it (not even the lease)
        el.replaceChildren(justLook(facts.existing.found));
        return;
    }
    if (facts.fresh) {
        // short leases so devices follow a LAN move; only on a click, so a page that merely
        // loads this one cannot change the router
        el.addEventListener('click', () => api('setup/lease', { action: 'start' }).catch(() => {}), { once: true });
    }
    const saved = load();
    // a first setup that was put back: the same answers, straight to "Ready to apply"
    const last = facts.last;
    const a = saved?.answers || {
        understood: false, advanced: false, trunk: facts.ports.find((p) => p.role === 'home')?.key || '',
        vlans: true, networks: ['guests', 'iot'], address_base: facts.address_base, lan: 'plan', ads: 'recommended',
        ids: facts.recommend.ids, gateway_monitor: true, ui_mode: 'simple',
        ...(last ? { ...last, understood: true, address_base: facts.address_base, trunk: last.trunk || facts.ports.find((p) => p.role === 'home')?.key || '' } : {}),
    };
    delete a.put_back;
    if (arrived) {
        Object.assign(a, { vlans: (facts.card || []).length > 1, ads: facts.protection?.ads ? a.ads : 'off', ids: facts.protection?.ids ? a.ids : 'off',
            ui_mode: facts.ui_mode || a.ui_mode });
    }
    let step = arrived ? 'done' : !facts.opnsense_too_old && saved?.step && STEPS.includes(saved.step) && saved.step !== 'done' ? saved.step
        : (!facts.opnsense_too_old && last?.put_back ? 'ready' : 'welcome');
    let card = arrived ? facts.card : null;
    let notEnded = null;
    let justMoved = arrived; // devices still take their new addresses
    const go = (s) => {
        step = s;
        store({ step, answers: a });
        draw();
        window.scrollTo(0, 0);
    };

    const header = () => {
        // "I know networking" skips the VLAN step, so it is not counted
        const shown = STEPS.filter((st) => st !== 'vlans' || !a.advanced);
        const n = shown.indexOf(step) + 1;
        return h('header', { class: 'cw-setup-head' },
            h('div', { class: 'cw-setup-brand' }, icon('logo'), h('strong', null, 'CalmWall'), h('span', { class: 'cw-muted' }, t('Setup'))),
            h('div', { class: 'cw-setup-progress' }, h('span', { class: 'cw-muted cw-small' }, t('Step %s of %s', n, shown.length)),
                h('span', { class: 'cw-setup-bars', 'aria-hidden': 'true' }, shown.map((_, i) => h('span', { class: i < n ? 'is-done' : '' })))));
    };
    const footer = (back, next) => h('footer', { class: 'cw-setup-foot' }, back || h('span'), next);
    const backBtn = () => button(t('Back'), { onclick: () => go(prevStep(step, a)) });
    const nextBtn = (label = t('Continue'), opts = {}) => button(label, { kind: 'primary', onclick: () => go(nextStep(step, a)), ...opts });
    const choiceCard = (name, checked, title, line, onpick, type = 'radio') => {
        const input = h('input', { type, name, checked, onchange: (e) => onpick(e.target.checked) });
        return h('label', { class: `cw-setup-choice${checked ? ' is-selected' : ''}` }, input,
            h('span', { class: 'cw-setup-choice-text' }, h('span', { class: 'cw-setup-choice-name' }, title), line ? h('span', { class: 'cw-muted' }, line) : null));
    };

    // the browser warning about the router's own certificate: expected
    const certNote = (address) => h('p', { class: 'cw-small cw-muted cw-cert-note' },
        t('Your browser may warn that the router page is "not secure" or "not private". That is expected for a home router: it made its own certificate, and the connection is still encrypted. Check that the address is %s, then continue.', address));

    // an OPNsense that cannot set a network's address yet: nothing can be set up before its update
    const tooOld = () => {
        const line = h('p', { class: 'cw-small', 'aria-live': 'polite' });
        const body = h('div', { class: 'cw-setup-body' });
        const updateNow = async (btn) => {
            btn.disabled = true;
            line.textContent = '';
            const c = await runCheck(checking);
            const st = await api('updates/status').catch(() => null);
            const row = st?.status === 'ok' ? st.rows.minor : null;
            btn.disabled = false;
            if (c.status !== 'ok' || st?.status !== 'ok' || st.problem) {
                // a failed check is never "no updates" (the router may have no DNS yet)
                line.textContent = c.message || t('OPNsense could not look for updates: %s Check the router\'s internet connection, then try again.',
                    st?.problem || t('no answer.'));
            } else if (!row) {
                line.textContent = t('OPNsense found no update. Update it in OPNsense: System › Firmware › Updates.');
            } else if (!row.through_calmwall) {
                line.textContent = `${row.why_not} ${t('Update it in OPNsense: System › Firmware › Updates.')}`;
            } else {
                line.textContent = '';
                // one update at a time: the button goes while it runs (the router refuses a second one too)
                await updateThroughCalmWall(row, st, body, () => { btn.hidden = true; }, { wizard: true });
                if (!isSignedOut()) {
                    render(el); // the update did not finish: the page as it is now
                }
            }
        };
        const checking = h('div', { 'aria-live': 'polite' });
        const btn = button(t('Update OPNsense now'), { kind: 'primary', onclick: () => updateNow(btn) });
        // back after the restart (or a reload) while the update still runs: its progress, no button
        const result = h('div');
        api('updates/status').then((st) => {
            if (st?.status === 'ok' && st.job) {
                btn.hidden = true;
                follow(body, st.job, st, { wizard: true });
            } else {
                result.replaceChildren(osUpdateResult(st) || '');
            }
        }).catch(() => {});
        body.replaceChildren(
            h('h1', null, t('First, update OPNsense')), result,
            notice('warn', t('This OPNsense (%s) is too old for CalmWall: it cannot set the address of a network yet. CalmWall needs the latest OPNsense update before it can set anything up.', facts.opnsense_version)),
            h('p', null, t('CalmWall can install the update for you. It makes a backup and a boot environment first, so the update can be undone. The router restarts once; this page waits and opens the setup again by itself.')),
            checking, line,
            h('p', { class: 'cw-small cw-muted' }, t('Or update it yourself: System › Firmware › Updates in OPNsense, or option 12 on the router\'s console.')));
        return [body, footer(h('span'), btn)];
    };

    const screens = {
        // protect the router login first: a new login happens at this same address,
        // so the wizard's answers stay; two-step login is offered, off by default
        login: () => {
            const body = h('div', { class: 'cw-setup-body' }, h('h1', null, t('Protect the router login')), loading());
            const cont = button(t('Continue'), { kind: 'primary' }); // its click is set once the login state is known
            api('security/get').then((r) => {
                if (r.admins_only) {
                    body.replaceChildren(h('h1', null, t('Protect the router login')), notice('info', r.message));
                    cont.onclick = () => go(nextStep(step, a));
                    return;
                }
                const L = r.login || {};
                const pw = L.password_default ? passwordFields(L.min_password) : null;
                const protectedNow = L.two_step === 'on';
                const setup = protectedNow ? null : twoStepSetup(L);
                const setupBox = setup ? h('div', { class: 'cw-setup-twostep', hidden: true }, setup.el) : null;
                const error = h('div', { 'aria-live': 'polite' });
                // two plain choices: a checkbox marked "optional" was not seen as a way to skip
                let two = false;
                const skipped = h('p', { class: 'cw-muted cw-small', hidden: true }, t('Skipped. You can turn it on later on the Router login page.'));
                const choose = (on) => {
                    two = on;
                    setupBox.hidden = !on;
                    skipped.hidden = on;
                    onBtn.setAttribute('aria-pressed', String(on));
                    skipBtn.setAttribute('aria-pressed', String(!on));
                    error.replaceChildren();
                    if (!on && !pw) {
                        go(nextStep(step, a));
                    }
                };
                const onBtn = button(t('Turn on two-step login'), { class: 'cw-setup-twostep-on', onclick: () => choose(true) });
                const skipBtn = button(t('Skip for now'), { class: 'cw-setup-twostep-skip', onclick: () => choose(false) });
                body.replaceChildren(h('h1', null, t('Protect the router login')),
                    h('p', { class: 'cw-setup-lead' }, t('Whoever logs in here can change your whole network. Two things keep strangers out.')),
                    h('section', { class: 'cw-setup-note' }, h('h2', null, t('Password')),
                        pw ? [h('p', null, t('The router still has the installer\'s password. Choose your own:')), pw.el]
                            : L.password_default === false ? h('p', null, t('✓ The router has its own password (not the installer\'s).'))
                                : h('p', null, t('Whether the router still has the installer\'s password could not be read. You can change it later on the Router login page.'))),
                    h('section', { class: 'cw-setup-note' }, h('h2', null, t('Two-step login'), h('span', { class: 'cw-muted cw-small' }, ` · ${t('optional')}`)),
                        protectedNow ? h('p', null, t('✓ On: the router page asks for a code from your phone and your password.'))
                            : [h('p', null, t('With two-step login, the router page also asks for a code from an app on your phone. Someone who learns your password still cannot log in.')),
                                h('div', { class: 'cw-setup-twostep-choice' }, onBtn, ' ', skipBtn), skipped, setupBox]),
                    error);
                cont.onclick = async () => {
                    if (pw && pw.check()) {
                        return;
                    }
                    if (two && !setup.ready()) {
                        error.replaceChildren(notice('error', t('Type a code from your authenticator app first, or choose Skip for now.')));
                        return;
                    }
                    if (two && !setup.othersOk()) {
                        error.replaceChildren(notice('error', t('Tick "I understand" for the users listed, or choose Skip for now.')));
                        return;
                    }
                    if (!pw && !two) {
                        go(nextStep(step, a));
                        return;
                    }
                    const current = await currentPassword(L);
                    if (current === null) {
                        return;
                    }
                    cont.disabled = true;
                    // after the new login, the wizard opens at this step again and shows what is on
                    const res = await api('security/protect', { password: pw ? pw.value() : '', repeat: pw ? pw.repeat() : '',
                        two_step: two ? '1' : '0', others_ok: two && setup.othersOk() ? '1' : '0', current });
                    if (res.status !== 'ok') {
                        error.replaceChildren(notice('error', res.message || t('Not changed.')));
                        cont.disabled = false;
                    }
                };
            }).catch((e) => body.replaceChildren(notice('error', e.message)));
            return [body, footer(backBtn(), cont)];
        },
        welcome: () => {
            if (facts.opnsense_too_old) {
                return tooOld();
            }
            const result = h('div');
            api('updates/status').then((st) => result.replaceChildren(osUpdateResult(st) || '')).catch(() => {});
            const ok = nextBtn(t('Start setup'), { disabled: !a.understood });
            const tick = h('input', { type: 'checkbox', checked: a.understood, onchange: (e) => { a.understood = e.target.checked; ok.disabled = !a.understood; store({ step, answers: a }); } });
            return [h('div', { class: 'cw-setup-body' },
                h('h1', null, t('Let\'s make your home network safe')), result,
                h('p', { class: 'cw-setup-lead' }, t('This takes about 5 minutes. You don\'t need to know anything about networks — we explain every step. You can change everything later.')),
                h('div', { class: 'cw-setup-cards' },
                    h('section', null, icon('networks'), h('h2', null, t('Separate networks')), h('p', null, t('Guests and smart devices (TV, speakers, plugs) get their own network, away from your computers and phones.'))),
                    h('section', null, icon('dns'), h('h2', null, t('No ads, no dangerous sites')), h('p', null, t('Blocked for every device in your home. Nothing to install on phones or TVs.'))),
                    h('section', null, icon('protection'), h('h2', null, t('Active Protection')), h('p', null, t('Watches internet traffic for attacks and viruses, and stops them.')))),
                h('section', { class: 'cw-setup-note' }, h('h2', null, t('What CalmWall changes')),
                    h('p', null, t('CalmWall adds its settings to your router (OPNsense). Nothing is hidden: everything it creates is marked "[CalmWall]". A backup of your current settings is made first. You can remove CalmWall at any time and your internet keeps working.'))),
                attribution(),
                h('details', { class: 'cw-setup-hw' }, h('summary', null, t('What hardware do I need?')),
                    h('table', { class: 'cw-table' },
                        h('thead', null, h('tr', null, [t('Internet speed'), t('Without Active Protection'), t('With Active Protection')].map((c) => h('th', { scope: 'col' }, c)))),
                        h('tbody', null, [['100 Mbit/s', t('any 2-core x86, 4 GB RAM'), t('4 cores, 8 GB')],
                            ['500 Mbit/s', t('4 cores (e.g. Intel N100), 8 GB'), t('6 cores (Intel Core i5 8th gen+), 8 GB')],
                            ['1 Gbit/s', t('Intel N100/N150, 8 GB'), t('Intel Core i5 10th gen+, 16 GB')],
                            ['2.5 Gbit/s', t('Intel Core i3/i5 10th gen+, 8 GB'), t('Intel Core i5 12th gen+, 16 GB')]].map((r) => h('tr', null, r.map((c) => h('td', null, c)))))),
                    h('p', { class: 'cw-small cw-muted' }, t('Approximate. At least two network ports; Intel network cards recommended (i210, i225, i226).'))),
                h('label', { class: 'cw-setup-tick' }, tick, t('I understand that CalmWall will change my router\'s settings.'))),
            footer(h('button', { type: 'button', class: 'cw-link-button', onclick: () => {
                a.advanced = true;
                a.ui_mode = 'advanced';
                a.understood = true;
                go('login');
            } }, t('I know networking — skip to advanced setup')), ok)];
        },
        ports: () => {
            const internet = facts.ports.find((p) => p.role === 'internet');
            const others = facts.ports.filter((p) => p.role !== 'internet');
            return [h('div', { class: 'cw-setup-body' },
                h('h1', null, t('Your ports')),
                h('p', { class: 'cw-setup-lead' }, t('Internet → CalmWall → your switch or Wi-Fi → your devices.')),
                h('section', { class: 'cw-setup-note' }, h('h2', null, t('Internet port'), tech('WAN')),
                    internet ? h('p', null, h('strong', null, `${internet.name} · ${internet.device}`), ' — ',
                        internet.addresses.length ? t('got an address from your provider (%s) ✓', internet.addresses[0]) : t('no address from your provider yet'))
                        : h('p', null, t('No internet port is set in OPNsense.')),
                    h('p', { class: 'cw-small cw-muted' }, t('To use another port for the internet, change it in OPNsense → Interfaces → Assignments.'))),
                h('h2', null, t('Home port'), tech('LAN, the trunk for the networks')),
                h('p', { class: 'cw-muted' }, t('The port that goes to your switch or Wi-Fi access point.')),
                h('div', { class: 'cw-setup-choices', role: 'radiogroup', 'aria-label': t('Home port') },
                    others.map((p) => choiceCard('cw-setup-trunk', a.trunk === p.key, `${p.name} · ${p.device}`,
                        p.addresses.length ? t('now %s', p.addresses.join(', ')) : '', () => { a.trunk = p.key; go(step); }))),
                others.length === 1 ? h('p', { class: 'cw-small cw-muted' }, t('This router has two ports: both are already chosen.')) : null),
            footer(backBtn(), nextBtn(t('Continue'), { disabled: !a.trunk }))];
        },
        vlans: () => [h('div', { class: 'cw-setup-body' },
            h('h1', null, t('Can your equipment keep networks apart?')),
            h('p', { class: 'cw-setup-lead' }, t('To have separate networks (for example one for guests), your switch or Wi-Fi access point must understand network numbers.'), tech('VLAN')),
            h('div', { class: 'cw-setup-choices', role: 'radiogroup', 'aria-label': t('Your equipment') },
                choiceCard('cw-setup-vlans', a.vlans, t('Yes, I have one'),
                    t('A switch or Wi-Fi system with its own settings page that mentions "VLAN" — for example UniFi, TP-Link Omada, or a "managed" / "smart" switch.'), () => { a.vlans = true; go(step); }),
                choiceCard('cw-setup-vlans', !a.vlans, t('No, or I\'m not sure'),
                    t('No problem. You get one well-protected home network now, with ad blocking and Active Protection. You can add separate networks later, when you get such a device.'), () => { a.vlans = false; go(step); })),
            h('section', { class: 'cw-setup-note' }, h('h2', null, t('How do I check?')),
                h('p', null, t('Simple rule: if your switch has no settings page (you just plug cables in), it cannot do this. If it has an app or a web page, look for the word "VLAN" or "802.1Q" in it.')),
                h('p', null, t('Think of it like apartment numbers: one cable can carry several networks, and the number tells the switch which "apartment" each device lives in.')))),
        footer(backBtn(), nextBtn())],
        networks: () => {
            // one address plan for the whole home, the LAN included
            const x = () => (a.address_base || '').split('.')[1] || '';
            const keep = () => facts.fresh && a.lan === 'keep' && !facts.lan_forced;
            const moves = () => facts.fresh && !keep() && facts.lan_subnet && facts.lan_subnet !== `${a.address_base}.1.0/24`;
            const kept = () => (facts.lan_subnet || '').replace(/\.0\/\d+$/, '.1');
            const planLine = () => [t('Home %s', moves() || !facts.lan_subnet ? `${a.address_base}.1.1` : kept()),
                ...facts.networks.filter((n) => a.vlans !== false && (a.networks.includes(n.id) || n.exists)).map((n) => `${n.name} ${a.address_base}.${n.tag}.1`)].join(' · ');
            const line = h('p', { class: 'cw-setup-planline', 'aria-live': 'polite' }, planLine());
            let cert = moves() ? certNote(`${ROUTER_SCHEME}//${a.address_base}.1.1`) : null;
            const error = h('p', { class: 'cw-field-error', role: 'alert' });
            const number = h('input', { type: 'text', id: 'cw-setup-x', value: x(), inputmode: 'numeric', maxlength: '3', autocomplete: 'off', class: 'cw-setup-x',
                'aria-label': t('The second number of your address plan, 2 to 254'),
                oninput: (e) => {
                    const v = e.target.value.trim();
                    const ok = /^\d{1,3}$/.test(v) && Number(v) >= 2 && Number(v) <= 254;
                    error.textContent = ok ? '' : t('A number from 2 to 254.');
                    if (ok) {
                        a.address_base = `10.${Number(v)}`;
                        line.textContent = planLine();
                        homeLine.textContent = homeText();
                        moveName.textContent = t('Move Home to %s', `${a.address_base}.1.x`);
                        if (cert) {
                            const fresh = certNote(`${ROUTER_SCHEME}//${a.address_base}.1.1`);
                            cert.replaceWith(fresh);
                            cert = fresh;
                        }
                        store({ step, answers: a });
                    }
                    cont.disabled = !ok;
                } });
            const homeText = () => moves() ? t('Home moves to %s.x', a.address_base + '.1') : facts.lan_subnet ? t('Home keeps %s', facts.lan_subnet.replace(/\.0\/\d+$/, '.x')) : '';
            const homeLine = h('span', { class: 'cw-small cw-setup-keeps' }, homeText());
            const moveName = h('span', null, t('Move Home to %s', `${a.address_base}.1.x`));
            const rows = facts.networks.map((n) => {
                const on = a.networks.includes(n.id);
                const input = h('input', { type: 'checkbox', checked: on || n.exists, disabled: n.exists, onchange: (e) => {
                    a.networks = e.target.checked ? [...new Set([...a.networks, n.id])] : a.networks.filter((v) => v !== n.id);
                    go(step);
                } });
                return h('label', { class: `cw-setup-net${on || n.exists ? ' is-selected' : ''}`, 'data-template': n.id }, input,
                    h('span', { class: 'cw-setup-choice-text' }, h('span', { class: 'cw-setup-choice-name' }, n.name, n.exists ? h('span', { class: 'cw-muted cw-small' }, ` · ${t('already set up')}`) : null),
                        h('span', { class: 'cw-muted' }, ({ guests: t('Internet only. Visitors cannot see your computers, phones or TV.'),
                            iot: t('TVs, speakers, smart plugs, light switches, robot vacuums. They get internet but cannot reach your computers and phones.'),
                            kids: t('Like Home, plus adult sites blocked and safe search in Google, Bing and YouTube.') })[n.id] || ''),
                        on && !n.exists ? h('span', { class: 'cw-small cw-setup-tag-line' }, t('Set number (VLAN) %s for %s in your switch / Wi-Fi.', n.tag, n.name)) : null),
                    h('span', { class: 'cw-setup-tag' }, t('Number %s', n.tag)));
            });
            const cont = nextBtn();
            const addresses = h('section', { class: 'cw-setup-note cw-setup-addresses' },
                h('h2', null, t('Addresses'), tech(t('address plan'))),
                h('p', null, t('Your home gets one address plan:'), ' ', h('strong', { class: 'cw-setup-plan-shape' }, '10.', number, '.x.x'), '. ',
                    t('Pick a number from 2 to 254 you will remember (your house or flat number works), or keep the one we picked.')),
                error, line,
                cert,
                facts.fresh && facts.lan_subnet ? (facts.lan_forced
                    ? h('p', { class: 'cw-small' }, t('Home has to move: it uses the same addresses as the internet side (%s).', facts.wan_addresses.join(', ')))
                    // two visible choices: what moving or keeping means is part of the choice
                    : h('div', { class: 'cw-setup-choices cw-setup-keep', role: 'radiogroup', 'aria-label': t('Addresses for Home') },
                        choiceCard('cw-setup-lan', a.lan !== 'keep', [moveName, h('span', { class: 'cw-muted' }, ` · ${t('recommended')}`)],
                            t('No address conflicts later. Devices that are connected now may need to reconnect.'), () => { a.lan = 'plan'; go(step); }),
                        choiceCard('cw-setup-lan', a.lan === 'keep', t('Keep %s for Home', facts.lan_subnet.replace(/\.0\/\d+$/, '.x')),
                            t('Nothing changes now. Later, connecting home from outside (VPN) can clash: hotels, friends, provider modems and travel routers use the same addresses.'),
                            () => { a.lan = 'keep'; go(step); }))) : null);
            return [h('div', { class: 'cw-setup-body' },
                h('h1', null, a.vlans !== false ? t('Which networks do you want?') : t('Your home network')),
                h('p', { class: 'cw-setup-lead' }, a.vlans !== false ? t('Devices in one network cannot see devices in another. Pick what fits your home — you can add more later.')
                    : t('One well-protected network for now. Separate networks can be added later, with the same address plan.')),
                h('div', { class: 'cw-setup-nets' },
                    h('div', { class: 'cw-setup-net is-home', 'data-template': 'home' }, h('input', { type: 'checkbox', checked: true, disabled: true, 'aria-label': t('Home') }),
                        h('span', { class: 'cw-setup-choice-text' }, h('span', { class: 'cw-setup-choice-name' }, t('Home'), h('span', { class: 'cw-muted cw-small' }, ` · ${t('always on')}`)),
                            h('span', { class: 'cw-muted' }, t('Your computers and phones. Works without any number.')), homeLine),
                        h('span', { class: 'cw-muted cw-small' }, t('no number'))),
                    a.vlans !== false ? rows : []),
                a.vlans !== false ? h('section', { class: 'cw-setup-note is-warn' }, h('h2', null, t('One thing you will do yourself')),
                    h('p', null, t('Each network has a number. After setup, you enter these numbers in your switch or Wi-Fi access point — for example: Wi-Fi name "Home-Guests" → number 20. At the end you get a card with all numbers, ready to print.'))) : null,
                addresses),
            footer(backBtn(), cont)];
        },
        protection: () => {
            const seg = (name, value, options, onpick) => h('div', { class: 'cw-segmented cw-setup-seg', role: 'group', 'aria-label': name },
                options.map(([v, label]) => h('button', { type: 'button', 'aria-pressed': String(v === value), class: v === value ? 'is-active' : '', onclick: () => onpick(v) }, label)));
            const adsOn = a.ads !== 'off';
            const idsOn = a.ids !== 'off';
            const sw = (label, on, onflip) => h('label', { class: 'cw-switch' }, h('input', { type: 'checkbox', role: 'switch', checked: on, 'aria-label': label, onchange: (e) => onflip(e.target.checked) }),
                h('span', { class: 'cw-switch-track', 'aria-hidden': 'true' }));
            return [h('div', { class: 'cw-setup-body' },
                h('h1', null, t('How should CalmWall protect you?')),
                h('section', { class: 'cw-setup-prot', 'data-part': 'ads' },
                    h('div', { class: 'cw-setup-prot-head' }, h('div', null, h('h2', null, t('Block ads and trackers'), tech(t('DNS filter'))),
                        h('p', { class: 'cw-muted' }, t('Removes ads and stops companies from following you — on phones, TVs and computers, with nothing to install.'))),
                    sw(t('Block ads and trackers'), adsOn, (on) => { a.ads = on ? 'recommended' : 'off'; go(step); })),
                    adsOn ? [seg(t('Ad blocking level'), a.ads, [['light', t('Light')], ['recommended', t('Recommended')], ['strict', t('Strict')]], (v) => { a.ads = v; go(step); }),
                        h('p', null, ({ light: t('Light: only the worst ads and trackers. Nothing breaks.'),
                            recommended: t('Recommended: blocks most ads and trackers. A website rarely breaks — if one does, you allow it with one click.'),
                            strict: t('Strict: blocks the most. Now and then a website or app needs an exception.') })[a.ads])] : null,
                    h('p', { class: 'cw-small cw-muted' }, t('Dangerous and fake sites are always blocked, even with ad blocking off.'))),
                h('section', { class: 'cw-setup-prot', 'data-part': 'ids' },
                    h('div', { class: 'cw-setup-prot-head' }, h('div', null, h('h2', null, t('Active Protection'), tech('intrusion prevention · IDS/IPS · Suricata')),
                        h('p', { class: 'cw-muted' }, t('Checks internet traffic for hacking attempts and infected devices calling home, and stops them.'))),
                    sw(t('Active Protection'), idsOn, (on) => { a.ids = on ? facts.recommend.ids : 'off'; go(step); })),
                    idsOn ? [seg(t('Active Protection level'), a.ids, idsChoices(facts.recommend.level), (v) => { a.ids = v; go(step); }),
                        h('p', null, ({ basic: t('Minimal: the most important checks, for a less powerful router.'),
                            recommended: t('Balanced: good protection for most homes, without slowing your internet.'),
                            maximum: t('Maximum: every check. Needs a strong router and can slow fast connections.') })[a.ids]),
                        a.ids === facts.recommend.ids ? h('p', { class: 'cw-ok-line' }, icon('check'), facts.recommend.line) : null,
                        h('p', { class: 'cw-setup-ids-mode' }, t('Active Protection starts with Only warn me: it shows threats and blocks nothing. You can turn on blocking later on the Protection page.'))]
                        : h('p', { class: 'cw-toggle-warning' }, icon('warn'), t('Active Protection stays off. You can turn it on any time on the Protection page.'))),
                idsOn ? h('button', { type: 'button', class: 'cw-link-button', onclick: () => { a.ids = 'off'; go(step); } }, t('I understand the risk — keep Active Protection off')) : null,
                h('label', { class: 'cw-setup-tick' }, h('input', { type: 'checkbox', checked: a.gateway_monitor, onchange: (e) => { a.gateway_monitor = e.target.checked; store({ step, answers: a }); } }),
                    h('span', null, t('Measure the connection quality'), h('span', { class: 'cw-muted cw-small' }, ` — ${t('a small ping to 1.1.1.1 every 5 seconds shows on the Overview how good your internet is.')}`)))),
            footer(backBtn(), nextBtn())];
        },
        ready: () => {
            const putBack = last?.put_back ? notice('warn', t('Last time the change was put back because it was not confirmed in time.')) : null;
            const body = h('div', { class: 'cw-setup-body' }, putBack, h('h1', null, t('Ready to apply')),
                h('p', { class: 'cw-setup-lead' }, t('Check the list. Nothing has changed on your router yet.')), loading());
            const apply = button(t('Apply'), { kind: 'primary', disabled: true });
            api('setup/preview', { answers: a }).then((p) => {
                const parts = [putBack, h('h1', null, t('Ready to apply')), h('p', { class: 'cw-setup-lead' }, t('Check the list. Nothing has changed on your router yet.'))];
                if (p.problems?.length) {
                    parts.push(notice('error', ...p.problems.map((x) => h('p', null, x))));
                }
                if (p.warnings?.length) {
                    parts.push(notice('warn', ...p.warnings.map((x) => h('p', null, x))));
                }
                parts.push(h('section', { class: 'cw-setup-note cw-setup-plan' }, h('h2', null, t('What will be done')),
                    h('ol', { class: 'cw-plan-steps' }, (p.steps || []).map((s) => h('li', null, s))),
                    h('details', null, h('summary', null, t('Show technical details')), h('pre', { class: 'cw-plan-tech' }, JSON.stringify(p.actions || [], null, 2)))));
                parts.push(h('section', { class: 'cw-setup-note is-ok' }, h('h2', null, t('How CalmWall keeps your network working')),
                    h('ul', null, [t('Checked before applying — a broken setting is never applied.'),
                        p.lan ? t('Home gets its new address as the last step. This step does not go back by itself: the page shows you the new address.')
                            : t('2 minutes to confirm — if you lose access, everything goes back by itself.'),
                        ...(p.safety?.length ? [t('Protection that can\'t lock you out — if Active Protection stops, CalmWall restarts it. If it keeps stopping, it switches to warnings only so your internet keeps working, and tells you.')] : [])]
                        .map((l) => h('li', null, l)))));
                body.replaceChildren(...parts);
                apply.disabled = p.status !== 'ok';
            }).catch((e) => body.replaceChildren(notice('error', e.message)));
            apply.addEventListener('click', async () => {
                apply.disabled = true;
                openApplying();
                try {
                    const r = await api('setup/save', { answers: a });
                    if (r.status !== 'ok') {
                        closeApplying();
                        body.prepend(notice('error', r.message || t('Not saved.')));
                        apply.disabled = false;
                        return;
                    }
                    const applied = await api('networks/apply', {});
                    // partial: applied, some open connections stayed; said on the last page
                    if (applied.status !== 'ok' && applied.status !== 'partial') {
                        body.prepend(notice('error', applied.status_msg || applied.message || t('The change could not be applied.')));
                        apply.disabled = false;
                        return;
                    }
                    card = r.card;
                    if (applied.move) {
                        // the LAN moves right after this answer: no confirm, the new address is the next step
                        closeApplying();
                        el.replaceChildren(moving(applied.move));
                        return;
                    }
                    notEnded = applied.status === 'partial' ? applied.message : null;
                    store({ step: 'done', answers: a, card });
                    go('done');
                } finally {
                    closeApplying();
                }
            });
            return [body, footer(backBtn(), apply)];
        },
        done: () => {
            const rows = card || load()?.card || [];
            const vlanCard = h('section', { class: 'cw-vlan-card' },
                h('div', { class: 'cw-vlan-card-head' }, h('h2', null, t('Enter these numbers in your switch or Wi-Fi access point')),
                    button(t('Print this card'), { onclick: () => window.print() })),
                h('table', { class: 'cw-table' },
                    h('thead', null, h('tr', null, [t('Network'), t('Number (VLAN)'), t('Example')].map((c) => h('th', { scope: 'col' }, c)))),
                    h('tbody', null, rows.map((r) => h('tr', null, r.map((c) => h('td', null, c)))))),
                h('p', { class: 'cw-small cw-muted' }, t('You find this card again on the Networks page.')));
            return [h('div', { class: 'cw-setup-body' },
                h('h1', null, t('Your network is ready')),
                notEnded ? notEndedNotice(notEnded) : null,
                justMoved ? justMovedNotice() : null,
                a.ids !== 'off' ? h('p', { class: 'cw-setup-lead' }, t('Active Protection is starting (up to 12 minutes).')) : null,
                certNote(location.host),
                a.vlans || a.advanced ? vlanCard : h('p', { class: 'cw-setup-lead' }, `${protectedLine(a)} ${t('Separate networks can be added any time on the Networks page.')}`),
                h('h2', null, t('How do you want to use CalmWall?')),
                h('div', { class: 'cw-setup-choices cols-2', role: 'radiogroup', 'aria-label': t('Mode') },
                    choiceCard('cw-setup-mode', a.ui_mode === 'simple', [t('Simple'), h('span', { class: 'cw-muted' }, ` · ${t('recommended')}`)],
                        t('Only the main things: your networks, protection on or off, alerts in plain words.'), () => { a.ui_mode = 'simple'; go(step); }),
                    choiceCard('cw-setup-mode', a.ui_mode === 'advanced', t('Advanced'),
                        t('All settings: levels, lists, rules, exceptions. For people who know networking.'), () => { a.ui_mode = 'advanced'; go(step); }))),
            footer(h('span', { class: 'cw-muted cw-small' }, t('You can switch modes any time.')),
                button(t('Go to my dashboard'), { kind: 'primary', onclick: async () => {
                    await api('setup/mode', { ui_mode: a.ui_mode }).catch(() => {});
                    await api('setup/lease', { action: 'end' }).catch(() => {});
                    setupDone(a.ui_mode);
                    try { sessionStorage.removeItem(KEY); } catch (e) { /* nothing kept */ }
                    document.body.classList.remove('is-setup');
                    location.hash = '#/overview';
                } }))];
        },
    };

    function draw() {
        el.replaceChildren(h('div', { class: 'cw-setup', 'data-step': step }, header(), ...screens[step]()));
    }
    draw();
}
