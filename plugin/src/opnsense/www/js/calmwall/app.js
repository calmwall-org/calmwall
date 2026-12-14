/*
 * CalmWall app shell: sidebar + hash router
 */
import { h } from 'cw/dom.js';
import { t, setStrings } from 'cw/i18n.js';
import { button, changeButton, icon, notice } from 'cw/ui.js';
import * as overview from 'cw/screens/overview.js';
import * as networks from 'cw/screens/networks.js';
import * as networkForm from 'cw/screens/network_form.js';
import * as events from 'cw/screens/events.js';
import * as health from 'cw/screens/health.js';
import * as backups from 'cw/screens/backups.js';
import * as firewall from 'cw/screens/firewall.js';
import * as updates from 'cw/screens/updates.js';
import * as leave from 'cw/screens/leave.js';
import * as dns from 'cw/screens/dns.js';
import * as protectionPage from 'cw/screens/protection_page.js';
import { api } from 'cw/api.js';
import { openOpnsense } from 'cw/opnsense.js';
import { nextTheme, savedTheme, setTheme } from 'cw/theme.js';
import { status as protectionStatus, stopBanner, stopButton } from 'cw/protection.js';
import { powerButtons, setUpdateRunning } from 'cw/power.js';
import { onRefresh, takeFlash } from 'cw/flash.js';
import { notEndedNotice } from 'cw/ended.js';
import { resumePending } from 'cw/confirm.js';
import { logOut, takeReturn } from 'cw/signedout.js';
import { resumeIdsProgress } from 'cw/ids_progress.js';
import { clearUnsaved, confirmLeave, unsavedCount } from 'cw/unsaved.js';
import { closeApplying } from 'cw/applying.js';
import { isNewInstall, isViewOnly, loadMode, mayPower, noAnswer, noAnswerLine, setMode, viewOnlyLine } from 'cw/mode.js';
import * as view from 'cw/screens/view.js';
import * as about from 'cw/screens/about.js';
import * as setup from 'cw/screens/setup.js';
import * as devices from 'cw/screens/devices.js';
import * as security from 'cw/screens/security.js';

setStrings(JSON.parse(document.getElementById('cw-strings')?.textContent || '{}'));

// three groups; Simple mode hides the Advanced items, View only the pages about what CalmWall manages
const NAV = [
    { label: t('Network'), items: [
        { id: 'overview', label: t('Overview'), href: '#/overview', icon: 'overview' },
        { id: 'networks', label: t('Networks'), href: '#/networks', icon: 'networks' },
        { id: 'firewall', label: t('Firewall'), href: '#/firewall', icon: 'firewall', advanced: true },
    ] },
    // two items, matching the two Overview cards
    { label: t('Protection'), manage: true, items: [
        { id: 'protection', label: t('Protection'), href: '#/protection', icon: 'protection' },
        { id: 'dns', label: t('DNS'), href: '#/dns-settings', icon: 'dns' },
    ] },
    { label: t('System'), items: [
        { id: 'health', label: t('Health'), href: '#/health', icon: 'health', badge: true },
        { id: 'backups', label: t('Backups'), href: '#/backups', icon: 'backups', manage: true },
        { id: 'updates', label: t('Updates'), href: '#/updates', icon: 'updates', dot: true },
        { id: 'events', label: t('Events'), href: '#/events', icon: 'events', advanced: true },
    ] },
];

const only = (item) => `${item.advanced ? ' cw-advanced-only' : ''}${item.manage ? ' cw-manage-only' : ''}`;

function navLink(item) {
    return h('a', { href: item.href, class: `cw-nav-link${only(item)}`, 'data-nav': item.id }, icon(item.icon), h('span', null, item.label),
        item.badge ? h('span', { class: 'cw-nav-badge', hidden: '' }) : null,
        item.dot ? h('span', { class: 'cw-nav-dot', hidden: '', title: t('An update is available') }) : null);
}

function themeButton() {
    const labels = { system: () => t('Theme: system'), light: () => t('Theme: light'), dark: () => t('Theme: dark') };
    const icons = { system: 'auto', light: 'sun', dark: 'moon' };
    let theme = savedTheme();
    const b = h('button', { type: 'button', class: 'cw-theme-button' });
    const draw = () => {
        b.replaceChildren(icon(icons[theme]));
        b.title = labels[theme]();
        b.setAttribute('aria-label', labels[theme]());
    };
    b.addEventListener('click', () => {
        theme = nextTheme(theme);
        setTheme(theme);
        draw();
    });
    draw();
    return b;
}

function buildShell(root) {
    const navGroups = NAV.map((g) => h('div', { class: `cw-nav-group${only(g)}`, role: 'group', 'aria-label': g.label },
        h('div', { class: 'cw-nav-group-label', 'aria-hidden': 'true' }, g.label), g.items.map(navLink)));
    const toSimple = h('button', { type: 'button', class: 'cw-link-button cw-mode-link cw-advanced-only cw-manage-only',
        onclick: async () => { if (await setMode('simple')) { navigate(shell); } } }, t('Switch to Simple mode'));
    // Simple mode: the way to the advanced features, next to the other settings (not only on the Overview)
    const toAdvanced = h('button', { type: 'button', class: 'cw-nav-link cw-nav-foot-link cw-simple-only',
        onclick: () => overview.showAdvanced() }, icon('firewall'), h('span', null, t('Advanced features')));
    const sidebar = h('aside', { class: 'cw-sidebar', id: 'cw-sidebar' },
        h('a', { href: '#/overview', class: 'cw-brand' }, icon('logo'), h('span', null, 'CalmWall')),
        h('nav', { 'aria-label': t('Main menu') }, navGroups),
        h('div', { class: 'cw-stop-slot' }),
        // sidebar bottom: the less used links, smaller
        h('div', { class: 'cw-nav-foot' },
            h('a', { href: '#/security', class: 'cw-nav-link cw-nav-foot-link cw-manage-only', 'data-nav': 'security' },
                icon('lock'), h('span', null, t('Router login'))),
            h('a', { href: '#/leave', class: 'cw-nav-link cw-nav-foot-link', 'data-nav': 'leave' },
                icon('leave'), h('span', null, t('Remove CalmWall'))),
            h('a', { href: '#/about', class: 'cw-nav-link cw-nav-foot-link', 'data-nav': 'about' },
                icon('info'), h('span', null, t('About'))),
            h('p', { class: 'cw-view-mode-line' }, t('Mode: View only')),
            // ends the OPNsense session, then the calm screen
            h('button', { type: 'button', class: 'cw-nav-link cw-nav-foot-link cw-logout', onclick: async () => { if (!unsavedCount() || await confirmLeave()) { logOut(); } } },
                icon('logout'), h('span', null, t('Log out'))),
            toAdvanced,
            toSimple),
        h('div', { class: 'cw-sidebar-foot' },
            h('a', { href: '/', target: '_blank', rel: 'noopener', class: 'cw-opnsense-link', onclick: (e) => openOpnsense(e, '/') },
                h('span', null, t('Open full OPNsense')), icon('external')),
            themeButton()));
    const menuButton = h('button', {
        type: 'button', class: 'cw-menu-button', 'aria-controls': 'cw-sidebar', 'aria-expanded': 'false',
        'aria-label': t('Menu'),
        onclick: () => {
            const open = sidebar.classList.toggle('is-open');
            menuButton.setAttribute('aria-expanded', String(open));
        },
    }, icon('menu'));
    const topbar = h('div', { class: 'cw-topbar' }, menuButton, h('span', { class: 'cw-topbar-brand' }, icon('logo'), 'CalmWall'));
    const main = h('main', { class: 'cw-main', id: 'cw-main', tabindex: '-1' });
    root.replaceChildren(topbar, sidebar, main);
    return { sidebar, main };
}

/** View only: the pages that only look; anything else opens the Overview */
function viewRoute(parts) {
    const pages = {
        networks: { nav: 'networks', screen: view.renderNetworks }, firewall: { nav: 'firewall', screen: view.renderRules },
        devices: { nav: 'overview', screen: devices.render }, health: { nav: 'health', screen: health.render },
        events: { nav: 'events', screen: events.render }, updates: { nav: 'updates', screen: updates.render },
        leave: { nav: 'leave', screen: leave.render }, about: { nav: 'about', screen: about.render },
    };
    const page = pages[parts[0]];
    if (!page) {
        if (parts.length && parts[0] !== 'overview') {
            window.history.replaceState(null, '', '#/overview');
        }
        return { nav: 'overview', screen: overview.render, params: {} };
    }
    return { ...page, params: parts[0] === 'devices' ? { network: parts[1] || '' } : {} };
}

function parseRoute() {
    const parts = (window.location.hash || '#/overview').replace(/^#\/?/, '').split('/').filter(Boolean);
    if (isViewOnly()) {
        return viewRoute(parts);
    }
    if (parts[0] === 'setup') {
        return { nav: 'setup', screen: setup.render, params: {} };
    }
    if (parts.length === 0 || parts[0] === 'overview') {
        return { nav: 'overview', screen: overview.render, params: {} };
    }
    if (parts[0] === 'devices') {
        // "Who is online": opened from the Devices counts
        return { nav: 'overview', screen: devices.render, params: { network: parts[1] || '' } };
    }
    if (parts[0] === 'networks' && parts[1] === 'new') {
        return { nav: 'networks', screen: networkForm.renderNew, params: {} };
    }
    if (parts[0] === 'networks' && parts[1]) {
        return { nav: 'networks', screen: networkForm.renderDetail, params: { uuid: parts[1] } };
    }
    if (parts[0] === 'networks') {
        return { nav: 'networks', screen: networks.render, params: {} };
    }
    if (parts[0] === 'firewall') {
        return { nav: 'firewall', screen: firewall.render, params: {} };
    }
    if (parts[0] === 'health') {
        return { nav: 'health', screen: health.render, params: {} };
    }
    if (parts[0] === 'backups') {
        return { nav: 'backups', screen: backups.render, params: {} };
    }
    if (parts[0] === 'dns-settings') {
        return { nav: 'dns', screen: dns.render, params: {} };
    }
    if (parts[0] === 'protection') {
        return { nav: 'protection', screen: protectionPage.render, params: {} };
    }
    if (parts[0] === 'dns') {
        // bookmarks of the former combined Protection & DNS page open Protection
        window.history.replaceState(null, '', '#/protection');
        return { nav: 'protection', screen: protectionPage.render, params: {} };
    }
    if (parts[0] === 'security') {
        return { nav: 'security', screen: security.render, params: {} };
    }
    if (parts[0] === 'updates') {
        return { nav: 'updates', screen: updates.render, params: {} };
    }
    if (parts[0] === 'leave') {
        return { nav: 'leave', screen: leave.render, params: {} };
    }
    if (parts[0] === 'events') {
        return { nav: 'events', screen: events.render, params: {} };
    }
    if (parts[0] === 'about') {
        return { nav: 'about', screen: about.render, params: {} };
    }
    return { nav: '', screen: null, params: {} };
}

// only the newest navigation may draw: a slow, older one (e.g. a refresh after Resume that started
// before a second click) must never put stale content back on the page
let navigation = 0;

/** a success message is about one moment: it must never stay next to a state that changed */
export const SUCCESS_MS = 5000;

function transient(el) {
    const remove = () => {
        el.classList.add('is-leaving');
        setTimeout(() => el.remove(), 200);
        document.removeEventListener('click', onClick, true);
    };
    const onClick = (e) => {
        if (!el.contains(e.target)) {
            remove();
        }
    };
    setTimeout(remove, SUCCESS_MS);
    // the click that caused this message has already happened; the next one ends it
    setTimeout(() => document.addEventListener('click', onClick, true), 0);
}

/** the dot on Updates: never blocks the page */
function updateDot(shell) {
    api('updates/status').then((st) => {
        const dot = shell.sidebar.querySelector('.cw-nav-dot');
        if (dot) {
            dot.hidden = !(st?.status === 'ok' && st.dot);
        }
        setUpdateRunning(shell.sidebar, Boolean(st?.job || st?.busy));
    }).catch(() => {});
}

async function navigate(shell) {
    const mine = ++navigation;
    const stale = () => mine !== navigation;
    const route = parseRoute();
    shell.sidebar.classList.remove('is-open');
    for (const link of shell.sidebar.querySelectorAll('[data-nav]')) {
        if (link.dataset.nav === route.nav) {
            link.setAttribute('aria-current', 'page');
        } else {
            link.removeAttribute('aria-current');
        }
    }
    const main = shell.main;
    if (document.body.classList.contains('is-setup') && route.nav !== 'setup' && isNewInstall()) {
        // the setup wizard was left before it was done: the LAN's normal DHCP lease comes back
        api('setup/lease', { action: 'end' }).catch(() => {});
    }
    document.body.classList.remove('is-setup'); // the setup wizard sets it again
    clearUnsaved();
    closeApplying();
    main.replaceChildren();
    updateDot(shell);
    // a dialog belongs to the screen it was opened on (e.g. browser Back while it is open)
    document.querySelectorAll('.cw-modal-overlay').forEach((m) => m.remove());
    if (noAnswer()) {
        // no mode known: no page, no change offered, and no claim about the router
        shell.sidebar.querySelector('.cw-stop-slot').replaceChildren();
        const retry = button(t('Retry'), { kind: 'primary', onclick: async () => {
            retry.disabled = true;
            await loadMode();
            navigate(shell);
        } });
        main.replaceChildren(h('div', { class: 'cw-notice cw-notice-warn cw-no-answer', role: 'alert' },
            h('span', null, noAnswerLine()), ' ', retry));
        return;
    }
    // emergency stop: red banner on every page + the sidebar button
    const protection = await protectionStatus();
    if (stale()) {
        return;
    }
    // View only: the Emergency stop is shown, disabled (it would change the router)
    // Restart and Shut down: only where the router allows them, and not before the setup is done
    shell.sidebar.querySelector('.cw-stop-slot').replaceChildren(isViewOnly()
        ? changeButton(t('Emergency stop'), { class: 'cw-stop-button' }) : stopButton(protection),
    isViewOnly() || isNewInstall() || !mayPower() ? null : powerButtons(Boolean(protection?.stop?.active)));
    const message = takeFlash();
    const container = h('div', { class: 'cw-screen' });
    // one atomic replace: whatever an older navigation drew is gone; its later writes go to a
    // container that is no longer on the page
    const flashEl = !message ? null : message.kind === 'not_ended' ? notEndedNotice(message.text) : notice(message.kind, message.text);
    // a new install: one line on every page until the setup wizard is done
    const setupLine = isNewInstall() && route.nav !== 'setup'
        ? h('div', { class: 'cw-notice cw-notice-info cw-setup-line' }, h('span', null, t('CalmWall is not set up yet.')), ' ',
            h('a', { href: '#/setup', class: 'cw-btn cw-btn-primary' }, t('Start setup'))) : null;
    // View only: said plainly at the top of every page
    const viewLine = isViewOnly() ? h('div', { class: 'cw-notice cw-notice-info cw-view-line' }, viewOnlyLine()) : null;
    main.replaceChildren(...[isViewOnly() ? null : stopBanner(protection), viewLine, setupLine, flashEl, container].filter(Boolean));
    if (flashEl && message.kind === 'success') {
        transient(flashEl);
    }
    if (!route.screen) {
        container.append(notice('error', t('This page does not exist.')));
        return;
    }
    try {
        await route.screen(container, route.params);
    } catch (e) {
        container.replaceChildren(notice('error', e.message || String(e)));
    }
    if (stale()) {
        return;
    }
    const heading = main.querySelector('h1');
    document.title = heading ? `${heading.textContent} · CalmWall` : 'CalmWall';
    main.focus({ preventScroll: true });
    window.scrollTo(0, 0);
}

// back from the login page (signedout.js, "?signin=1"): the page the user was on; a saved page
// is used only then (opened any other way, the address wins) and always cleared
const back = takeReturn();
if (location.search.includes('signin=1')) {
    history.replaceState(null, '', location.pathname + (back || location.hash));
}
const shell = buildShell(document.getElementById('cw-app'));
// leaving a page with changes not applied yet asks first; "No" goes back to it
let shownHash = location.hash;
const onHash = async () => {
    if (location.hash === shownHash) {
        return;
    }
    if (unsavedCount() && !(await confirmLeave())) {
        history.replaceState(null, '', shownHash || '#/overview');
        return;
    }
    shownHash = location.hash;
    navigate(shell);
};
onRefresh(() => navigate(shell));
// a reload must resume a pending confirm or a running Active Protection job, not lose it
loadMode().then(() => {
    // a new install starts in the setup wizard, whatever page was asked for
    if (isNewInstall() && !location.hash.startsWith('#/setup')) {
        history.replaceState(null, '', '#/setup');
        shownHash = location.hash;
    }
    // a click before the mode is known would open a page in the wrong mode
    window.addEventListener('hashchange', onHash);
    shownHash = location.hash;
    return navigate(shell);
}).then(() => resumePending()).then(() => resumeIdsProgress());
