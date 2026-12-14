import { render } from 'preact';
import { html } from 'htm/preact';
import { appUpdated } from './api.js';
import { appConfig } from './config.js';

/*
 * Settings pages the browser draws itself, area by area: an address an area knows (route()) is
 * drawn beside the settings sidebar, a column per level, its data from the API (the server's page
 * brings only its first data, seed()). From a page drawn here the others open in place, Back and
 * Forward too; other pages load as before (Livewire). A page that can't be drawn here (not theirs
 * to see) loads from the server, which says why.
 *
 * Livewire keeps a copy of each page it showed, for Back, under the entry it last made or went
 * back to. Pages open in place only from one drawn here (or from Back and Forward), so whatever
 * Livewire keeps under an address drawn here is a page drawn here, which draws itself anew.
 */

const routes = [];
let seq = 0;
/** The levels drawn ({ key, element }, in order) and the drill-down they're in. */
let shown = [];
let shownIn = null;
/** The page drawn or being drawn: its drill-down and address. */
let at = { root: null, address: null };
/** The page as loaded in full, until it's drawn. */
let first = true;
/** A page handed to Livewire (away()), which isn't drawn here. */
let passing = false;

/**
 * An address the app draws (its path, :name for each part, as the app's urls give it) and how:
 * open(params) gives the page, or null to load it from the server: { title, fullTitle (the
 * window's, else the title's), current: [the sidebar row's address, 'page' or 'true'], levels:
 * [{ key, title, width ('narrow', 'medium' or 'wide'), back: { href, text }, actions, content }] }.
 * params has the address's parts and its query; where(params), when given, says which addresses
 * of the pattern are drawn here (the others are the server's).
 */
export function route(pattern, open, where = null) {
    const keys = [];
    const path = new URL(pattern, window.location.href).pathname
        .replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
        .replace(/:(\w+)/g, (all, key) => {
            keys.push(key);
            return '([^/]+)';
        });
    routes.push({ regex: new RegExp('^' + path + '/?$'), keys, open, where });
}

/** The route an address is drawn by, with its params; null when the server draws it. */
export function match(address) {
    const url = new URL(address, window.location.href);
    if (url.origin !== window.location.origin) {
        return null;
    }
    for (const candidate of routes) {
        const found = candidate.regex.exec(url.pathname);
        if (found) {
            const params = Object.fromEntries(url.searchParams);
            candidate.keys.forEach((key, index) => {
                params[key] = decodeURIComponent(found[index + 1]);
            });
            if (candidate.where && !candidate.where(params)) {
                continue;
            }
            return { route: candidate, params };
        }
    }
    return null;
}

/**
 * The data the server's page came with (its JSON in selector), else null. Read once and taken out,
 * so a copy Livewire keeps for Back doesn't bring it again as it was.
 */
export function seed(selector) {
    const element = document.querySelector(selector);
    if (!element) {
        return null;
    }
    element.remove();
    try {
        return JSON.parse(element.textContent);
    } catch (error) {
        return null;
    }
}

/** The settings' drill-down (layouts/app), where pages are drawn. */
function drilldown() {
    return document.querySelector('.f-drilldown[data-app-routes]');
}

/** Whether the page is one drawn here. */
function drawn() {
    const root = drilldown();
    return !!root && root === shownIn && shown.length > 0;
}

function toast(message, tone) {
    if (message && window.Tallport && window.Tallport.toast) {
        window.Tallport.toast(message, tone);
    }
}

/** The server's page: by Livewire while it does it, else loaded in full; with replace, in place of this entry. */
function away(address, { replace = false, message = null, tone = 'success' } = {}) {
    if (replace) {
        window.location.replace(address);
        return;
    }
    if (window.Livewire && window.Livewire.navigate) {
        if (message) {
            document.addEventListener('livewire:navigated', () => setTimeout(() => toast(message, tone)), { once: true });
        }
        passing = true;
        window.Livewire.navigate(address);
        passing = false;
        return;
    }
    window.location.href = address;
}

/**
 * Draws an address here: history 'push' (a new entry), 'replace' (this entry's address) or null
 * (Back or Forward: the entry's own). With a message, says what happened once there. One that
 * can't be drawn here is the server's page (with keep, the page stays as it is).
 */
async function draw(address, { history = 'push', message = null, tone = 'success', keep = false } = {}) {
    const mine = ++seq;
    const found = match(address);
    let page = null;
    try {
        page = found ? await found.route.open(found.params) : null;
    } catch (error) {
        page = null;
    }
    if (mine !== seq || !drilldown()) {
        return;
    }
    if (!page) {
        if (!keep) {
            away(address, { replace: history !== 'push', message, tone });
        }
        return;
    }
    const url = new URL(address, window.location.href);
    const path = url.pathname + url.search + url.hash;
    if (history === 'push') {
        window.history.pushState({ tallport_route: true }, '', path);
    } else if (history === 'replace') {
        window.history.replaceState({ ...(window.history.state || {}), tallport_route: true }, '', path);
    }
    show(page);
    toast(message, tone);
}

/**
 * Goes to an address: in place from a page drawn here when it's one too, else the server's page.
 * With a message, says what happened (a toast) once there.
 */
export function go(address, { replace = false, message = null, tone = 'success' } = {}) {
    if (drawn() && !appUpdated() && match(address)) {
        return draw(address, { history: replace ? 'replace' : 'push', message, tone });
    }
    ++seq;
    away(address, { message, tone });
    return Promise.resolve();
}

/** The server's page, also for an address drawn here (what only it shows changed, such as the layout's). */
export function load(address, { message = null, tone = 'success' } = {}) {
    ++seq;
    away(address, { message, tone });
}

/** A level: its title row (the way back, the title, its actions) above its own scrolling page. */
function Level({ level, titleId }) {
    const width = level.width === 'wide' ? ' f-page--wide' : level.width === 'medium' ? '' : ' f-page--narrow';
    return html`<header class="f-drilldown__header">
            ${level.back && html`<a class="f-button f-button--ghost f-back" href=${level.back.href}><svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg><span>${level.back.text}</span></a>`}
            <h2 class="f-drilldown__title" id=${titleId} tabindex="-1">${level.title}</h2>
            ${level.actions && html`<div class="f-drilldown__actions">${level.actions}</div>`}
        </header>
        <div class="f-pane__scroll"><div class=${'f-page' + width}><div class="f-page__body">${level.content}</div></div></div>`;
}

/**
 * The page's levels after the sidebar's: a level the page had already stays as it is (its state
 * too), the others are drawn anew and what else was there goes (the server's levels, those of a
 * copy Livewire kept); the title and the sidebar's current row follow.
 */
function show(page) {
    const root = drilldown();
    forget(root);
    const drop = from => {
        shown.slice(from).forEach(old => {
            render(null, old.element);
            old.element.remove();
        });
        shown = shown.slice(0, from);
    };
    page.levels.forEach((level, index) => {
        if (shown[index] && shown[index].key !== level.key) {
            drop(index);
        }
        if (!shown[index]) {
            const element = document.createElement('section');
            element.className = 'f-drilldown__column';
            element.id = 'level-' + level.key;
            element.setAttribute('data-app-level', level.key);
            element.setAttribute('aria-labelledby', 'level-' + level.key + '-title');
            root.appendChild(element);
            shown.push({ key: level.key, element });
        }
        render(html`<${Level} level=${level} titleId=${'level-' + level.key + '-title'} />`, shown[index].element);
    });
    drop(page.levels.length);
    const live = new Set(shown.map(level => level.element));
    root.querySelectorAll(':scope > .f-drilldown__column:not(.f-sidebar)').forEach(element => live.has(element) || element.remove());
    at = { root, address: window.location.href };
    document.title = page.fullTitle || page.title + ' - ' + appConfig().app_name;
    const heading = document.querySelector('.app-drilldown > h1');
    if (heading) {
        heading.textContent = page.title;
    }
    root.querySelectorAll('.f-sidebar a.f-sidebar__item[aria-current]').forEach(link => link.removeAttribute('aria-current'));
    const row = [...root.querySelectorAll('.f-sidebar a.f-sidebar__item:not(.app-sidebar__account-card)')]
        .find(link => link.getAttribute('href') === page.current[0]);
    if (row) {
        row.setAttribute('aria-current', page.current[1]);
    }
    document.dispatchEvent(new CustomEvent('tallport:routed'));
}

/** Levels drawn in a page Livewire has since replaced (root is the page's drill-down now): unmounted. */
function forget(root) {
    if (shownIn !== root) {
        shown.forEach(old => render(null, old.element));
        shown = [];
        shownIn = root;
    }
}

/** The page loaded (in full or by Livewire): drawn here when its address is one. */
export function start() {
    const root = drilldown();
    const full = first;
    first = false;
    forget(root);
    if (!root || (root === at.root && window.location.href === at.address) || !match(window.location.href)) {
        return;
    }
    at = { root, address: window.location.href };
    // Loaded in full, the page stays as it is when it can't be drawn (rather than load again).
    draw(window.location.href, { history: 'replace', keep: full });
}

export function listen() {
    // A link to a page drawn here, and any link of one: in place (the server's pages by Livewire).
    document.addEventListener('click', event => {
        const link = event.target.closest && event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
            || (link.target && link.target !== '_self') || link.hasAttribute('download')) {
            return;
        }
        const url = new URL(link.href, window.location.href);
        if (url.origin !== window.location.origin || (url.hash && url.pathname === window.location.pathname)) {
            return;
        }
        if (match(url.href) || link.closest('[data-app-level]')) {
            event.preventDefault();
            const dialog = link.closest('dialog[open]');
            if (dialog) {
                dialog.close();
            }
            go(url.href);
        }
    });
    // Livewire's links and its Back and Forward: drawn here when they can be (from a page drawn
    // here, or any entry's address drawn here).
    document.addEventListener('alpine:navigate', event => {
        const detail = event.detail || {};
        const address = detail.url ? String(detail.url) : null;
        if (passing || !address || appUpdated() || !match(address) || !drilldown() || !(detail.history || drawn())) {
            return;
        }
        event.preventDefault();
        draw(address, { history: detail.history ? null : 'push' });
    });
    // Livewire shows another page: one being drawn isn't any more.
    document.addEventListener('alpine:navigating', () => {
        ++seq;
    });
    // Back and Forward to entries of pages drawn here (Livewire's own are above).
    window.addEventListener('popstate', event => {
        const state = event.state || {};
        if (!state.tallport_route || (state.alpine && state.alpine.snapshotIdx)) {
            return;
        }
        if (drilldown() && !appUpdated()) {
            draw(window.location.href, { history: null });
        } else {
            window.location.reload();
        }
    });
}
